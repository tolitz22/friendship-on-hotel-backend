<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Hotel;
use App\Models\User;
use App\Support\PlatformAccess;
use Illuminate\Console\Command;

final class CheckPlatformAdmin extends Command
{
    protected $signature = 'pms:platform-admin-check {id : Existing operator user ID}';
    protected $description = 'Diagnose platform administrator access without modifying any records';

    public function handle(): int
    {
        $id = (string) $this->argument('id');
        if (preg_match('/\A[1-9][0-9]*\z/', $id) !== 1) {
            $this->error('Supply the actual numeric user ID.');
            return self::FAILURE;
        }

        $user = User::find($id);
        if (!$user) {
            $this->error('No user exists with that ID in the connected database.');
            return self::FAILURE;
        }

        $configured = array_map(static fn ($value): string => trim((string) $value), (array) config('platform.admin_ids', []));
        $allowed = PlatformAccess::allowed($user);
        $this->table(['Check', 'Result'], [
            ['User ID', (string) $user->id],
            ['Active user', $user->is_active ? 'Yes' : 'No'],
            ['Password change required', $user->must_change_password ? 'Yes' : 'No'],
            ['ID in effective platform allowlist', in_array($id, $configured, true) ? 'Yes' : 'No'],
            ['Hotel memberships (including inactive)', (string) $user->memberships()->count()],
            ['Hotels in database', (string) Hotel::count()],
            ['Platform access', $allowed ? 'Allowed' : 'Denied'],
            ['Configuration cached', app()->configurationIsCached() ? 'Yes' : 'No'],
        ]);
        return $allowed ? self::SUCCESS : self::FAILURE;
    }
}
