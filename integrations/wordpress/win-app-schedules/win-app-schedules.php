<?php
/**
 * Plugin Name: Win App Schedules
 * Description: Lets the Win App read and edit this site's screening sessions over the REST API. Exposes the session's schedule fields (date, time, venue, ticket link, button, map pin, host logo) and nothing else.
 * Version:     0.2.0
 * Author:      Fence
 */

if (! defined('ABSPATH')) {
    exit; // Loaded outside WordPress.
}

/**
 * The screening records on the adv-film theme.
 *
 * The theme already publishes `session` to the REST API (title, status,
 * region, season, area), but not its ACF fields, so the date, venue and ticket
 * link can be neither read for past shows nor written at all. This plugin adds
 * one REST field, `win_app_fields`, that carries exactly the fields below and
 * no others, and one read-only route describing them.
 *
 * Install with Plugins -> Add New -> Upload Plugin, or drop the file into
 * wp-content/mu-plugins/. It changes nothing about the theme, the records or
 * the schedule pages; it only lets an authenticated editor reach them.
 */
const WIN_APP_SCHEDULES_POST_TYPE = 'session';

const WIN_APP_SCHEDULES_VERSION = '0.2.0';

/**
 * The fields the Win App may read and write, by the name they are stored
 * under. An allowlist, not a passthrough: anything else on a session stays out
 * of reach of the API.
 */
const WIN_APP_SCHEDULES_FIELDS = [
    'location',
    'venue',
    'tbc',
    'date_time_start_utc',
    'date_time_end_utc',
    'date_time_zone',
    'date_time_zone_manual',
    'action_link',
    'facebook_link',
    'kind',
    'status',
    'latitude',
    'longitude',
    'hosted_by',
];

/**
 * Readable, never writable. Empty since 0.2.0, when the host logo became
 * writable (as an image already in this site's media library, nothing else).
 */
const WIN_APP_SCHEDULES_READ_ONLY = [];

/** Returned by win_app_schedules_clean() for a value that must not be stored. */
const WIN_APP_SCHEDULES_SKIP = "\0win-app-skip";

/**
 * Every ACF field on a session, keyed by the meta name it is stored under.
 *
 * A field inside an ACF group is stored as `{group}_{field}`, which is what
 * the theme's feed shows (date_time_start_utc may be the group date_time's
 * start_utc). Flattening the same way means the allowlist above names one
 * thing whichever way the theme nests its fields.
 *
 * @return array<string, array{key: string, parent: ?string, field: array}>
 */
function win_app_schedules_field_map(): array
{
    static $map = null;

    if ($map !== null) {
        return $map;
    }

    $map = [];

    if (! function_exists('acf_get_field_groups')) {
        return $map;
    }

    $walk = function (array $fields, string $prefix, ?string $parent) use (&$walk, &$map) {
        foreach ($fields as $field) {
            $name = $prefix.$field['name'];
            if (($field['type'] ?? '') === 'group' && ! empty($field['sub_fields'])) {
                $walk($field['sub_fields'], $name.'_', $field['key']);
                continue;
            }
            $map[$name] = ['key' => $field['key'], 'parent' => $parent, 'field' => $field];
        }
    };

    foreach (acf_get_field_groups(['post_type' => WIN_APP_SCHEDULES_POST_TYPE]) as $group) {
        $walk(acf_get_fields($group) ?: [], '', null);
    }

    return $map;
}

/**
 * Make one incoming value safe to store, by what the field is.
 *
 * The caller is already an authenticated editor, but these values end up on a
 * public page, so nothing is stored as it arrived: text loses its markup, a
 * link must be http(s), a date must be a date, a choice must be one the field
 * offers. A value that fails comes back empty, or as the skip marker when
 * blanking the field would be worse than leaving it alone.
 */
function win_app_schedules_clean(int $post_id, string $name, $value)
{
    if (is_array($value) || is_object($value)) {
        return WIN_APP_SCHEDULES_SKIP;
    }

    $map = win_app_schedules_field_map();

    switch ($name) {
        case 'tbc':
            return empty($value) ? 0 : 1;

        case 'action_link':
        case 'facebook_link':
            return esc_url_raw(trim((string) $value), ['http', 'https']);

        case 'date_time_start_utc':
        case 'date_time_end_utc':
            $v = trim((string) $value);
            return preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $v) ? $v : '';

        case 'latitude':
        case 'longitude':
            if ($value === '' || $value === null || ! is_numeric($value)) {
                return '';
            }
            $n = (float) $value;
            $max = $name === 'latitude' ? 90 : 180;
            return ($n >= -$max && $n <= $max) ? (string) $n : '';

        case 'hosted_by':
            // The host logo: an image already in this site's media library,
            // by its attachment id. The Win App uploads to the library first
            // (core /wp/v2/media, under the editor's own upload rights) and
            // then points the session at it. Empty or 0 removes the logo.
            if ($value === '' || $value === null || (string) $value === '0') {
                return '';
            }
            if (! ctype_digit((string) $value)) {
                return WIN_APP_SCHEDULES_SKIP;
            }
            $attachment = (int) $value;
            return get_post_type($attachment) === 'attachment' && wp_attachment_is_image($attachment)
                ? $attachment
                : WIN_APP_SCHEDULES_SKIP;

        case 'date_time_zone':
        case 'kind':
        case 'status':
            $v = sanitize_text_field((string) $value);
            if ($v === '') {
                return '';
            }
            $choices = $map[$name]['field']['choices'] ?? null;
            if (is_array($choices) && ! array_key_exists($v, $choices)) {
                // Not on the list. Only acceptable as the value already stored
                // (an old record re-saved untouched); anything else is refused.
                return (string) get_post_meta($post_id, $name, true) === $v ? $v : WIN_APP_SCHEDULES_SKIP;
            }
            return $v;

        default:
            return sanitize_text_field((string) $value);
    }
}

/** Write one allowlisted field the way ACF itself would store it. */
function win_app_schedules_write(int $post_id, string $name, $value): void
{
    if (in_array($name, WIN_APP_SCHEDULES_READ_ONLY, true)) {
        return;
    }

    $value = win_app_schedules_clean($post_id, $name, $value);
    if ($value === WIN_APP_SCHEDULES_SKIP) {
        return;
    }

    $map = win_app_schedules_field_map();
    $known = $map[$name] ?? null;

    if ($known && $known['parent'] === null) {
        update_field($known['key'], $value, $post_id); // Top-level field.
        return;
    }

    // A field inside a group, or one ACF cannot place: store the value and its
    // field reference under the flattened name, exactly as ACF does for a
    // group's sub field, so the theme reads it back unchanged.
    update_post_meta($post_id, $name, is_string($value) ? wp_slash($value) : $value);
    if ($known) {
        update_post_meta($post_id, '_'.$name, $known['key']);
    }
}

add_action('rest_api_init', function () {
    if (! function_exists('get_field')) {
        return; // ACF inactive; nothing to expose.
    }

    register_rest_field(WIN_APP_SCHEDULES_POST_TYPE, 'win_app_fields', [
        'get_callback' => function ($post) {
            $out = [];
            foreach (WIN_APP_SCHEDULES_FIELDS as $name) {
                // The stored value, not the formatted one: a select gives its
                // key, an image its attachment id, a date its stored string.
                $value = get_post_meta($post['id'], $name, true);
                $out[$name] = $value === '' ? null : $value;
            }
            // The logo as a picture, so the Win App can show it without a
            // second request per session.
            $logo = (int) ($out['hosted_by'] ?? 0);
            $out['hosted_by_url'] = $logo ? (wp_get_attachment_image_url($logo, 'medium') ?: null) : null;
            return $out;
        },
        'update_callback' => function ($value, $post) {
            if (! is_array($value)) {
                return;
            }
            foreach ($value as $name => $field_value) {
                if (in_array($name, WIN_APP_SCHEDULES_FIELDS, true)) {
                    win_app_schedules_write((int) $post->ID, $name, $field_value);
                }
            }
            // The theme derives things from these fields when a session is
            // saved in wp-admin (the local start time, the map pin). A REST
            // save writes the fields after the post itself, so run the same
            // ACF save hooks again now that the values are in place.
            do_action('acf/save_post', (int) $post->ID);
            clean_post_cache((int) $post->ID);
        },
        'schema' => [
            'description' => 'The session schedule fields the Win App reads and writes.',
            'type' => 'object',
            // Edit context only: WordPress then leaves the field out of every
            // anonymous response, and shows it only to someone who may edit
            // the session.
            'context' => ['edit'],
        ],
    ]);

    // What each field is and which values it takes, from ACF itself, so the
    // Win App's form offers the theme's real choices (time zones, button
    // states, show kinds) rather than a copy that drifts.
    register_rest_route('win-app/v1', '/session-fields', [
        'methods' => 'GET',
        'permission_callback' => function () {
            $type = get_post_type_object(WIN_APP_SCHEDULES_POST_TYPE);
            return $type && current_user_can($type->cap->edit_others_posts);
        },
        'callback' => function () {
            $map = win_app_schedules_field_map();
            $out = [];
            foreach (WIN_APP_SCHEDULES_FIELDS as $name) {
                $field = $map[$name]['field'] ?? null;
                $out[$name] = $field ? [
                    'label' => $field['label'] ?? $name,
                    'type' => $field['type'] ?? null,
                    'choices' => $field['choices'] ?? null,
                    'required' => ! empty($field['required']),
                    'instructions' => $field['instructions'] ?? '',
                    'default' => $field['default_value'] ?? null,
                    'read_only' => in_array($name, WIN_APP_SCHEDULES_READ_ONLY, true),
                ] : null;
            }
            return [
                'version' => WIN_APP_SCHEDULES_VERSION,
                'fields' => $out,
            ];
        },
    ]);
});
