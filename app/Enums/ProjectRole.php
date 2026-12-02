<?php

namespace App\Enums;

enum ProjectRole: string
{
    case Admin = 'admin';
    case Member = 'member';
    case Viewer = 'viewer';

    public function canWrite(): bool
    {
        return $this !== self::Viewer;
    }

    public function canManage(): bool
    {
        return $this === self::Admin;
    }

    /** 5-D5: the strongest of $roles (values; nulls ignored), or null. Relies on cases() listing the strongest first. */
    public static function highest(array $roles): ?self
    {
        foreach (self::cases() as $role) {
            if (in_array($role->value, $roles, true)) {
                return $role;
            }
        }

        return null;
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
