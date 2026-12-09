<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Branch extends Model
{
    protected $fillable = [
        'company_id',
        'name',
        'code',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(company::class, 'company_id');
    }

    public function organizationAssignments(): HasMany
    {
        return $this->hasMany(organization_assignment::class, 'branch_id');
    }

    public function rosters(): HasMany
    {
        return $this->hasMany(Roster::class, 'branch_id');
    }
}
