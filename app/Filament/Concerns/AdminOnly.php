<?php

namespace App\Filament\Concerns;

use Illuminate\Database\Eloquent\Model;

/**
 * Ресурс доступний лише адміну: прихований з меню, URL повертає 403.
 */
trait AdminOnly
{
    public static function can(string $action, ?Model $record = null): bool
    {
        return (bool) auth()->user()?->isAdmin() && parent::can($action, $record);
    }
}
