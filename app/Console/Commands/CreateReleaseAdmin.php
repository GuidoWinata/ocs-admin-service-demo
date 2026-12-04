<?php

namespace App\Console\Commands;

use App\Models\User;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

class CreateReleaseAdmin extends Command
{
    protected $signature = 'ocs:admin {email?} {--name=Release Admin}';

    protected $description = 'Buat atau atur ulang akun admin rilis OCS melalui terminal server';

    public function handle(): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('Jalankan secara interaktif agar kata sandi tidak tercatat pada argumen proses.');

            return self::FAILURE;
        }
        $email = $this->argument('email') ?? $this->ask('Email admin');
        $password = $this->secret('Kata sandi baru (minimum 12 karakter, maksimum 72 byte)');
        $confirmation = $this->secret('Ulangi kata sandi baru');
        $validator = Validator::make(
            ['email' => $email, 'password' => $password, 'password_confirmation' => $confirmation, 'name' => $this->option('name')],
            [
                'email' => ['required', 'email', 'max:255'],
                'password' => [
                    'required', 'string', 'min:12', 'confirmed',
                    function (string $attribute, mixed $value, Closure $fail): void {
                        if (is_string($value) && strlen($value) > 72) {
                            $fail('Kata sandi maksimum 72 byte. Huruf atau simbol non-ASCII dapat memakai lebih dari satu byte.');
                        }
                    },
                ],
                'name' => ['required', 'string', 'max:100'],
            ],
        );
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }
        $user = User::query()->firstOrNew(['email' => $email]);
        $user->fill(['name' => $this->option('name'), 'password' => $password]);
        $user->is_release_admin = true;
        $user->save();
        $this->info('Akun admin siap. Login melalui /login.');

        return self::SUCCESS;
    }
}
