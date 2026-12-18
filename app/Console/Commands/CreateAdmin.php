<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class CreateAdmin extends Command
{
    protected $signature = 'video:admin {login}';

    protected $description = 'Создать администратора видеоархива';

    public function handle(): int
    {
        $login = $this->argument('login');
        $password = $this->secret('Пароль');
        if (! is_string($password) || strlen($password) < 12 || strlen($password) > 72 || User::whereLogin($login)->exists()) {
            $this->error('Нужны свободный логин и пароль длиной от 12 до 72 байт.');

            return self::FAILURE;
        }
        $admin = new User(['login' => $login, 'name' => 'Администратор', 'password' => $password]);
        $admin->is_admin = true;
        $admin->save();

        return self::SUCCESS;
    }
}
