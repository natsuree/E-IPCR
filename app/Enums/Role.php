<?php

namespace App\Enums;

enum Role: string
{
    case Teaching = 'teaching';
    case NonTeaching = 'nonteaching';
    case DepartmentHead = 'depthead';
    case Dean = 'dean';
    case Vpaa = 'vpaa';
    case Hr = 'hr';
    case Admin = 'admin';

    public function label(): string
    {
        return match ($this) {
            self::Teaching => 'Teaching Employee',
            self::NonTeaching => 'Non-Teaching Employee',
            self::DepartmentHead => 'Department Head',
            self::Dean => 'Dean/Director',
            self::Vpaa => 'VPAA',
            self::Hr => 'HR Personnel',
            self::Admin => 'Administrator',
        };
    }

    /** Route-name and URL prefix for this role's own pages. */
    public function prefix(): string
    {
        return match ($this) {
            self::Teaching, self::NonTeaching => 'employee',
            default => $this->value,
        };
    }

    public function isEmployee(): bool
    {
        return in_array($this, [self::Teaching, self::NonTeaching], true);
    }

    public function isReviewer(): bool
    {
        return in_array($this, [self::DepartmentHead, self::Dean, self::Vpaa, self::Hr], true);
    }

    /** The employee type an account of this role is evaluated as, if any. */
    public function employeeType(): ?string
    {
        return match ($this) {
            self::Teaching => 'teaching',
            self::NonTeaching => 'nonteaching',
            default => null,
        };
    }

    /** The IPCR status that means "waiting at this reviewer's step". */
    public function reviewStatus(): ?IpcrStatus
    {
        return match ($this) {
            self::DepartmentHead => IpcrStatus::Submitted,
            self::Dean => IpcrStatus::WithDean,
            self::Vpaa => IpcrStatus::WithVpaa,
            self::Hr => IpcrStatus::WithHr,
            default => null,
        };
    }

    /** Roles that file new IPCRs: teaching personnel only while config('eipcr.teaching_only') is on. */
    public static function filingRoles(): array
    {
        return config('eipcr.teaching_only', true) ? [self::Teaching] : [self::Teaching, self::NonTeaching];
    }

    /** @return list<string> employee types that can have new IPCRs and templates */
    public static function filingTypes(): array
    {
        return array_map(fn (self $r) => $r->employeeType(), self::filingRoles());
    }

    /**
     * Roles the Administrator may give an account. Non-Teaching is offered only when it is
     * allowed, or to keep an existing non-teaching account as it is.
     *
     * @return array<string, string>
     */
    public static function assignable(?self $current = null): array
    {
        return array_filter(self::options(), fn (string $label, string $value) => $value !== self::NonTeaching->value
            || in_array(self::NonTeaching, self::filingRoles(), true) || $current === self::NonTeaching, ARRAY_FILTER_USE_BOTH);
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        $options = [];
        foreach (self::cases() as $role) {
            $options[$role->value] = $role->label();
        }

        return $options;
    }
}
