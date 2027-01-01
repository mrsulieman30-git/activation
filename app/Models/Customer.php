<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Customer extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $hidden = ['sync_api_key', 'sync_api_secret'];

    protected $casts = ['modules' => 'array'];

    /** What the signed licence tells the installation to show, freeze or hide. */
    public function licensePlan(): array
    {
        $overrides = collect($this->modules ?? [])->filter()->map(fn ($state, $module) => "{$module}:{$state}");

        return ['edition' => $this->edition ?: 'hospital', 'modules' => $overrides->implode(',')];
    }

    public function serialKeys()
    {
        return $this->hasMany(SerialKey::class);
    }
}
