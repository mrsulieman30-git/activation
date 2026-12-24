<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SerialKey extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $casts = [
        'expires_at' => 'datetime',
    ];

    protected static function booted()
    {
        static::creating(function ($serialKey) {
            if (empty($serialKey->key_value)) {
                $serialKey->key_value = collect(range(1, 4))
                    ->map(fn() => strtoupper(\Illuminate\Support\Str::random(4)))
                    ->join('-');
            }
        });
    }

    /**
     * Why this key may not be used right now, or null when it may.
     */
    public function blockedReason(): ?string
    {
        if ($this->status !== 'active') {
            return $this->status;
        }

        if ($this->expires_at && $this->expires_at->isPast()) {
            return 'expired';
        }

        // Customer is suspended or terminated (cancelled).
        if ($this->customer && $this->customer->status && $this->customer->status !== 'active') {
            return 'suspended';
        }

        return null;
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function activationRequests()
    {
        return $this->hasMany(ActivationRequest::class);
    }
}
