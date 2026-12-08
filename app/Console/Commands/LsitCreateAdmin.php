<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Models\Role;
use App\Models\User;
use App\Models\UserPreference;
use App\Services\AssignmentService;
use App\Services\AuditLogger;
use App\Support\Access\AccessService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class LsitCreateAdmin extends Command
{
    protected $signature = 'lsit:create-admin
        {--name= : Full name}
        {--email= : Sign-in email}
        {--role=ceo : ceo or super_admin}
        {--generate : Generate a strong password and save it to a private one-time file instead of prompting}';

    protected $description = 'Securely create a group-level administrator. No default password exists; this is the only way to create the first account.';

    public function handle(AssignmentService $assignments, AuditLogger $audit): int
    {
        $roleKey = (string) $this->option('role');
        if (! in_array($roleKey, ['ceo', 'super_admin'], true)) {
            $this->error('Role must be ceo or super_admin.');

            return self::FAILURE;
        }

        $result = AccessService::runAsSystem(function () use ($roleKey, $assignments, $audit) {
            $org = Organization::query()->first();
            $role = $org ? Role::query()->where('organization_id', $org->id)->where('key', $roleKey)->first() : null;
            if (! $org || ! $role) {
                $this->error('Run "php artisan lsit:setup" first.');

                return null;
            }

            $name = $this->option('name') ?: $this->ask('Full name');
            $email = Str::lower((string) ($this->option('email') ?: $this->ask('Email')));
            $validator = Validator::make(['name' => $name, 'email' => $email], [
                'name' => ['required', 'string', 'max:255'],
                'email' => ['required', 'email', 'max:255'],
            ]);
            if ($validator->fails()) {
                $this->error($validator->errors()->first());

                return null;
            }
            if (User::withTrashed()->where('email', $email)->exists()) {
                $this->error('An account with this email already exists. Nothing was changed.');

                return null;
            }

            $savedTo = null;
            if ($this->option('generate')) {
                $password = Str::password(24, true, true, true, false);
                $dir = storage_path('app/private/setup');
                File::ensureDirectoryExists($dir, 0700);
                $savedTo = $dir.'/admin-credentials-'.Str::lower((string) Str::ulid()).'.txt';
                File::put($savedTo, "LSIT Business OS first sign-in\nEmail: {$email}\nPassword: {$password}\n\nSign in, change this password, then delete this file.\n");
                chmod($savedTo, 0600);
            } else {
                if (! $this->input->isInteractive()) {
                    $this->error('Non-interactive: use --generate or run in a terminal.');

                    return null;
                }
                $password = $this->secret('Password (min 12 chars, upper+lower+number)');
                if ($password !== $this->secret('Repeat password')) {
                    $this->error('Passwords do not match.');

                    return null;
                }
                $check = Validator::make(['password' => $password], ['password' => [Password::min(12)->letters()->mixedCase()->numbers()]]);
                if ($check->fails()) {
                    $this->error($check->errors()->first());

                    return null;
                }
            }

            $user = DB::transaction(function () use ($org, $name, $email, $password, $role, $assignments, $audit) {
                $user = User::query()->create([
                    'organization_id' => $org->id, 'name' => $name, 'email' => $email,
                    'password' => $password, 'is_active' => true,
                ]);
                UserPreference::query()->create(['user_id' => $user->id, 'locale' => 'en', 'theme' => 'light']);
                $assignments->grant($user, $role, AccessService::GROUP);
                $audit->record('user.created_via_cli', ['actor' => null, 'subject_type' => 'user', 'subject_id' => $user->uuid, 'new' => ['role' => $role->key]]);

                return $user;
            });

            return ['user' => $user, 'file' => $savedTo];
        });

        if (! $result) {
            return self::FAILURE;
        }
        $this->info('Administrator created: '.$result['user']->email);
        if ($result['file']) {
            $this->warn('One-time credentials were saved to a private file (mode 600): '.$result['file']);
            $this->warn('Read it once over a secure channel, sign in, change the password, then delete the file.');
        }

        return self::SUCCESS;
    }
}
