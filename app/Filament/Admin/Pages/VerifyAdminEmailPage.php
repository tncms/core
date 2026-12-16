<?php

declare(strict_types=1);

namespace App\Filament\Admin\Pages;

use Filament\Pages\Page;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Livewire\Attributes\Locked;
use TheNguyen\CMS\Security\Identity\AdminEmailVerification;
use TheNguyen\CMS\Security\Identity\AdminVerifyEmail;

/**
 * Administrator e-mail verification (/admin/verify-admin).
 *
 * Each signed-in account verifies its own address. Information only for the Core updater: an
 * unverified address never blocks an upgrade and verification never approves anything. The page is
 * part of the admin panel, so it is closed like every admin page until the security identity cutover
 * is applied (no bypass of the fail-closed authorization).
 */
class VerifyAdminEmailPage extends Page
{
    public const RESULT_KEY = 'tncms_verify_admin_result';

    protected static ?string $slug = 'verify-admin';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.admin.pages.verify-admin';

    #[Locked]
    public ?string $result = null;

    public static function canAccess(): bool
    {
        return auth()->check();
    }

    public function getTitle(): string
    {
        return tn_trans('Administrator e-mail verification');
    }

    public function mount(): void
    {
        $request = request();

        if ($request->query->has('signature')) {
            $user = $this->account();
            $result = $user === null ? 'unsupported' : $this->service()->confirm(
                $user,
                (string) $request->query('id', ''),
                (string) $request->query('hash', ''),
                URL::hasValidSignature($request),
            );
            session()->flash(self::RESULT_KEY, $result);

            // Drop the signed parameters from the address bar and history.
            $this->redirect(static::getUrl());

            return;
        }

        $this->result = session()->get(self::RESULT_KEY);
    }

    public function send(): void
    {
        $user = $this->account();
        $this->result = $user === null ? 'unsupported' : $this->service()->send($user);
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $user = $this->account();
        $service = $this->service();
        $isSuper = app('cms.permission')->isSuperAdmin(auth()->user());

        return [
            'email' => $user?->getEmailForVerification(),
            'verified' => $user?->hasVerifiedEmail() ?? false,
            'mail' => $service->mailStatus(),
            // The mailer name and its configuration problem are shown to Super Administrators only.
            'showMailDetail' => $isSuper,
            'expiry' => AdminVerifyEmail::expiryMinutes(),
            'sendMax' => AdminEmailVerification::SEND_MAX,
            'sendWindow' => intdiv(AdminEmailVerification::SEND_DECAY_SECONDS, 60),
            'accounts' => $isSuper ? $service->privilegedAccounts() : [],
            'currentId' => (int) auth()->id(),
            'mailSettingsUrl' => $isSuper && class_exists(MailSettingsPage::class) ? MailSettingsPage::getUrl() : null,
            'updaterUrl' => $isSuper && Route::has('cms.upgrade.index') ? route('cms.upgrade.index') : null,
            'message' => $this->message($this->result),
        ];
    }

    /** @return array{tone: string, text: string}|null */
    private function message(?string $result): ?array
    {
        return match ($result) {
            'sent' => ['tone' => 'success', 'text' => tn_trans('A verification link was sent to your e-mail address. Open it while signed in to this account.')],
            'verified' => ['tone' => 'success', 'text' => tn_trans('Your e-mail address is verified.')],
            'already_verified' => ['tone' => 'success', 'text' => tn_trans('Your e-mail address is already verified.')],
            'mail_unavailable' => ['tone' => 'danger', 'text' => tn_trans('No e-mail was sent: this site cannot deliver e-mail yet. Configure the mail transport first.')],
            'untrusted_origin' => ['tone' => 'danger', 'text' => tn_trans('No e-mail was sent: the site address (APP_URL) is not a trusted origin, so a verification link cannot be issued.')],
            'delivery_failed' => ['tone' => 'danger', 'text' => tn_trans('The e-mail could not be delivered. Check the mail settings and try again later.')],
            'throttled' => ['tone' => 'warning', 'text' => tn_trans('Too many attempts. Wait a few minutes before trying again.')],
            'invalid' => ['tone' => 'danger', 'text' => tn_trans('This verification link is invalid or has expired, or the e-mail address has changed. Request a new link.')],
            'not_owner' => ['tone' => 'danger', 'text' => tn_trans('This verification link belongs to another account. Each administrator verifies their own address while signed in.')],
            'unsupported' => ['tone' => 'danger', 'text' => tn_trans('This account cannot be verified here.')],
            default => null,
        };
    }

    private function account(): (Model&MustVerifyEmail)|null
    {
        $user = auth()->user();

        return $user instanceof Model && $user instanceof MustVerifyEmail ? $user : null;
    }

    private function service(): AdminEmailVerification
    {
        return app(AdminEmailVerification::class);
    }
}
