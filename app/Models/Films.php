<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Films extends Model
{
    use HasFactory;
    protected $fillable = [
        'name',
        'website_url',
        'country',
        'image',
    ];

    public function events()
    {
        return $this->hasMany(Events::class, 'film_id');
    }
}
