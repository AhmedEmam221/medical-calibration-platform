<?php

namespace App\Models;

use App\Support\Roles;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens;
    use HasFactory;

    protected $fillable = [
        'organization_id',
        'branch_id',
        'name',
        'email',
        'password',
        'role',
        'phone',
        'job_title',
        'is_active',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'branch_id' => 'integer',
        'email_verified_at' => 'datetime',
        'is_active' => 'boolean',
    ];

    /**
     * Laravel 9 has no built-in "hashed" cast, so the password is hashed here whenever a
     * plain-text value is assigned. Values that are already bcrypt/argon hashes are kept as-is.
     */
    public function setPasswordAttribute($value): void
    {
        if (! is_string($value) || $value === '') {
            $this->attributes['password'] = $value;

            return;
        }

        $info = password_get_info($value);
        $this->attributes['password'] = $info['algo'] !== null ? $value : \Illuminate\Support\Facades\Hash::make($value);
    }

    /* ------------------------------------------------------------------ */
    /* Relationships                                                       */
    /* ------------------------------------------------------------------ */

    public function organization()
    {
        return $this->belongsTo(Organization::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function organizations()
    {
        return $this->belongsToMany(Organization::class, 'organization_user')
            ->withPivot('role')
            ->withTimestamps();
    }

    public function assignments()
    {
        return $this->hasMany(EngineerAssignment::class, 'engineer_id');
    }

    public function notifications()
    {
        return $this->hasMany(Notification::class);
    }

    /* ------------------------------------------------------------------ */
    /* Role helpers                                                        */
    /* ------------------------------------------------------------------ */

    public function hasRole(string ...$roles): bool
    {
        return in_array($this->role, $roles, true);
    }

    public function isAdmin(): bool
    {
        return $this->role === Roles::ADMIN;
    }

    public function isCustomer(): bool
    {
        return $this->role === Roles::CUSTOMER;
    }

    public function isEngineer(): bool
    {
        return $this->role === Roles::FIELD_ENGINEER;
    }

    /** Admin, customer service, technical reviewer or final approver (calibration company staff). */
    public function isStaff(): bool
    {
        return in_array($this->role, Roles::STAFF, true);
    }

    /**
     * Organizations the user may access.
     *
     * Staff can access every organization (handled by policies); customers and engineers are
     * scoped to their primary organization plus any memberships in organization_user.
     *
     * @return array<int, int>
     */
    public function organizationIds(): array
    {
        $ids = $this->organization_id ? [(int) $this->organization_id] : [];

        foreach ($this->organizations()->pluck('organizations.id') as $id) {
            $ids[] = (int) $id;
        }

        return array_values(array_unique($ids));
    }

    /* ------------------------------------------------------------------ */
    /* Engineer assignment helpers                                         */
    /* ------------------------------------------------------------------ */

    /** Any assignment (active or historical) on the request. */
    public function isAssignedToRequest(int $requestId): bool
    {
        return EngineerAssignment::where('calibration_request_id', $requestId)
            ->where('engineer_id', $this->id)
            ->exists();
    }

    public function isActiveAssignee(int $requestId): bool
    {
        return EngineerAssignment::where('calibration_request_id', $requestId)
            ->where('engineer_id', $this->id)
            ->where('is_active', true)
            ->exists();
    }

    public function isAssignedToEquipment(int $equipmentId): bool
    {
        return CalibrationRequestItem::where('equipment_id', $equipmentId)
            ->whereHas('request.assignments', function ($query) {
                $query->where('engineer_id', $this->id);
            })
            ->exists();
    }

    public function isAssignedToBranch(int $branchId): bool
    {
        $assignedRequest = CalibrationRequest::where('branch_id', $branchId)
            ->whereHas('assignments', function ($query) {
                $query->where('engineer_id', $this->id);
            })
            ->exists();

        if ($assignedRequest) {
            return true;
        }

        return Equipment::where('branch_id', $branchId)
            ->whereHas('requestItems.request.assignments', function ($query) {
                $query->where('engineer_id', $this->id);
            })
            ->exists();
    }
}
