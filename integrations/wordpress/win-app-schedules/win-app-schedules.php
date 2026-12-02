<?php
/**
 * Plugin Name: Win App Schedules
 * Description: Lets the Win App read and edit this site's screening sessions over the REST API. Exposes the session's schedule fields (date, time, venue, ticket link, button) and nothing else.
 * Version:     0.1.0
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

/** Write one allowlisted field the way ACF itself would store it. */
function win_app_schedules_write(int $post_id, string $name, $value): void
{
    $map = win_app_schedules_field_map();
    $known = $map[$name] ?? null;

    if ($known && $known['parent'] === null) {
        update_field($known['key'], $value, $post_id); // Top-level field.
        return;
    }

    // A field inside a group, or one ACF cannot place: store the value and its
    // field reference under the flattened name, exactly as ACF does for a
    // group's sub field, so the theme reads it back unchanged.
    update_post_meta($post_id, $name, $value);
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
            'context' => ['view', 'edit'],
        ],
    ]);

    // What each field is and which values it takes, from ACF itself, so the
    // Win App's form offers the theme's real choices (time zones, button
    // states, show kinds) rather than a copy that drifts.
    register_rest_route('win-app/v1', '/session-fields', [
        'methods' => 'GET',
        'permission_callback' => function () {
            return current_user_can('edit_posts');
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
                ] : null;
            }
            return [
                'version' => '0.1.0',
                'fields' => $out,
            ];
        },
    ]);
});
