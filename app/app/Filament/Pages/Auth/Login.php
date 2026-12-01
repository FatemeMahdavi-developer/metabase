<?php

namespace App\Filament\Pages\Auth;

use Filament\Notifications\Notification;
use Filament\Pages\Auth\Login as BaseLogin;

class Login extends BaseLogin
{
    protected function throwFailureValidationException(): never
    {
        Notification::make()->title('ورود انجام نشد')
            ->body(e(__('filament-panels::pages/auth/login.messages.failed')))->danger()->send();

        parent::throwFailureValidationException();
    }
}
