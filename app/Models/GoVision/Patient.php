<?php

namespace App\Models\GoVision;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Patient extends Model
{
    protected $table = 'gv_patients';

    protected $fillable = ['owner_id', 'name', 'phone', 'extra_contact', 'email', 'cpf', 'cpf_last4'];

    protected $hidden = ['phone', 'extra_contact', 'email', 'cpf'];

    protected function casts(): array
    {
        return ['name' => 'encrypted', 'phone' => 'encrypted', 'extra_contact' => 'encrypted', 'email' => 'encrypted', 'cpf' => 'encrypted'];
    }

    public function cases(): HasMany
    {
        return $this->hasMany(CaseFile::class, 'patient_id')->latest();
    }

    public function scopeOwnedBy($q, int $ownerId)
    {
        return $q->where('owner_id', $ownerId);
    }
}
