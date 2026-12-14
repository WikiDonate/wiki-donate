<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MailIntegrationProject extends Model
{
    protected $fillable = [
        'name',
        'domains',
        'recipient',
        'is_active',
    ];

    protected $casts = [
        'domains' => 'array',
        'is_active' => 'boolean',
    ];

    public function matchesHost(string $host): bool
    {
        $host = strtolower(rtrim(trim($host), '.'));

        foreach ((array) $this->domains as $domain) {
            if (strtolower(rtrim(trim((string) $domain), '.')) === $host) {
                return true;
            }
        }

        return false;
    }
}
