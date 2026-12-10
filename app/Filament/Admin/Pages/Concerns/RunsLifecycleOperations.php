<?php

declare(strict_types=1);

namespace App\Filament\Admin\Pages\Concerns;

use App\Filament\Admin\Pages\ConfirmPasswordPage;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use TheNguyen\CMS\Security\LifecycleActor;
use TheNguyen\CMS\Security\SecurityInvariantViolation;

/**
 * Admin pages run plugin/theme lifecycle operations
 * as the signed-in user; the service authorizes them. A refusal becomes a danger
 * notification (with a password-confirmation link when recent authentication is
 * missing), never a 500.
 */
trait RunsLifecycleOperations
{
    protected function lifecycleActor(): LifecycleActor
    {
        return LifecycleActor::current();
    }

    /**
     * @template T
     *
     * @param  \Closure(LifecycleActor): T  $operation
     * @return T|null null when refused
     */
    protected function runLifecycle(\Closure $operation): mixed
    {
        try {
            return $operation($this->lifecycleActor());
        } catch (SecurityInvariantViolation $e) {
            $notification = Notification::make()
                ->title(tn_trans('Not allowed'))
                ->body($e->getMessage())
                ->danger()
                ->persistent();

            if ($e->reasonCode() === 'reauth_required') {
                $notification->actions([
                    Action::make('confirm')
                        ->label(tn_trans('Confirm password'))
                        ->url(ConfirmPasswordPage::urlReturningTo(static::getUrl())),
                ]);
            }

            $notification->send();

            return null;
        }
    }
}
