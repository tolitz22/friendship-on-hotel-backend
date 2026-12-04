<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;

final class PlatformAccess
{
    /** Parse a comma-separated list, allowing one matching outer quote pair. */
    public static function parseAdminIds(string $value): array
    {
        $value = trim($value);
        if (strlen($value) >= 2 && in_array($value[0], ['"', "'"], true)
            && $value[0] === substr($value, -1)) {
            $value = substr($value, 1, -1);
        }

        return array_values(array_unique(array_filter(
            array_map('trim', explode(',', $value)),
            static fn (string $id): bool => preg_match('/\A[1-9][0-9]*\z/', $id) === 1,
        )));
    }

    public static function allowed(?User $user): bool
    {
        if (! $user || ! $user->is_active || $user->must_change_password) {
            return false;
        }
        $ids = array_map(static fn ($id): string => trim((string) $id), (array) config('platform.admin_ids', []));

        // Dedicated accounts only: a hotel administrator must never be able
        // to manage a platform operator's password or membership permissions.
        return in_array((string) $user->id, $ids, true) && ! $user->memberships()->exists();
    }
}
