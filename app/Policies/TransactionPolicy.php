<?php

namespace App\Policies;

use App\Models\Transaction;
use App\Models\User;

/**
 * Оператор може лише переглядати й додавати транзакції,
 * редагувати й видаляти — тільки адмін.
 */
class TransactionPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Transaction $transaction): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, Transaction $transaction): bool
    {
        return $user->isAdmin();
    }

    public function delete(User $user, Transaction $transaction): bool
    {
        return $user->isAdmin();
    }

    public function deleteAny(User $user): bool
    {
        return $user->isAdmin();
    }
}
