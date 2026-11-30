<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

class MakeAdmin extends Command
{
    protected $signature = 'make:admin
                            {name=Admin}
                            {email=admin@example.com}
                            {password=123123q}
                            {--operator : Оператор — доступ лише до транзакцій (без редагування й видалення)}';

    protected $description = 'Створює адмін-юзера';

    public function handle()
    {
        $name = $this->argument('name');
        $email = $this->argument('email');
        $password = $this->argument('password');

        if (User::where('email', $email)->exists()) {
            $this->error("Користувач з email {$email} вже існує!");
            return;
        }

        User::create([
            'name' => $name,
            'email' => $email,
            'password' => Hash::make($password),
            'role' => $this->option('operator') ? User::ROLE_OPERATOR : User::ROLE_ADMIN,
        ]);

        $label = $this->option('operator') ? 'Оператор' : 'Адмін-юзер';
        $this->info("{$label} {$name} створений! Email: {$email}");
    }
}
