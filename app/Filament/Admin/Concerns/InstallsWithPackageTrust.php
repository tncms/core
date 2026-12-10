<?php

declare(strict_types=1);

namespace App\Filament\Admin\Concerns;

use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\FileUpload;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Locked;
use TheNguyen\CMS\PackageTrust\ManualInstallOutcome;
use TheNguyen\CMS\Support\InstallResult;

/**
 * Package-trust transport + per-attempt override confirmation for the manual
 * extension install pages.
 *
 * - The optional attestation sidecar is a separate local upload, shown only when
 *   a trust mode is active. It is never fetched remotely or inferred from names.
 * - When the policy answers REQUIRE_OVERRIDE (UNSIGNED / UNKNOWN_SIGNER; only a
 *   Super Admin ever gets this answer), the page keeps the upload and shows an
 *   explicit warning with the package identity, classification, reason and
 *   sha256, plus an unchecked confirmation. Re-submitting with it checked passes
 *   ONLY that sha256 for THIS attempt; the server re-verifies the bytes, so a
 *   different file needs a new confirmation. Nothing is remembered afterwards:
 *   no "always trust", no signer enrolment, no query-string bypass.
 */
trait InstallsWithPackageTrust
{
    /**
     * Display state for the confirmation round. Locked against client edits; even so it is not
     * trusted: the server re-verifies the staged bytes and the Super Admin role on every attempt.
     *
     * @var array{sha256: string, classification: string, reason: string, slug: ?string, version: ?string}|null
     */
    #[Locked]
    public ?array $pendingOverride = null;

    /** @return list<\Filament\Schemas\Components\Component|\Filament\Forms\Components\Field> */
    protected function packageTrustComponents(): array
    {
        return [
            FileUpload::make('attestation')
                ->label(tn_trans('Package attestation (optional)'))
                ->helperText(tn_trans('The signed .attestation.json supplied with this package. It is verified locally against the pinned trust root; nothing is downloaded.'))
                ->acceptedFileTypes(['application/json', 'text/plain', 'application/octet-stream'])
                ->maxSize(64)
                ->disk('local')
                ->directory('tncms-installer-uploads')
                ->visibility('private')
                ->storeFiles(true)
                ->visible(fn (): bool => extension_installer()->trustMode()->isActive()),

            Section::make(tn_trans('Untrusted package'))
                ->schema([
                    Text::make(fn (): string => $this->pendingOverrideSummary()),
                    Checkbox::make('override_confirm')
                        ->label(tn_trans('I accept the risk and install this exact package once. This does not trust its signer or future versions.'))
                        ->default(false),
                ])
                ->visible(fn (): bool => $this->pendingOverride !== null),
        ];
    }

    /**
     * Run one install attempt with the trust inputs from the form state.
     *
     * @param  callable(string $zip, ?string $attestation, ?string $confirmedSha256): InstallResult  $install
     */
    protected function installWithPackageTrust(array $state, string $zipPath, callable $install): InstallResult
    {
        $attestationPath = $this->trustUploadPath($state['attestation'] ?? null);
        $attestation = $attestationPath === null ? null : (string) Storage::disk('local')->get($attestationPath);
        $confirmed = ($state['override_confirm'] ?? false) === true && $this->pendingOverride !== null
            ? $this->pendingOverride['sha256']
            : null;

        $result = $install(Storage::disk('local')->path($zipPath), $attestation, $confirmed);

        $trust = $result->trust;
        if ($trust !== null && $trust->outcome === ManualInstallOutcome::RequireOverride && $trust->sha256() !== null) {
            // Keep the uploads for the explicit confirmation round; nothing was installed.
            $this->pendingOverride = [
                'sha256' => $trust->sha256(),
                'classification' => (string) $trust->result?->classification->value,
                'reason' => (string) $trust->result?->reason,
                // Unsigned packages carry no verified identity: show what the manifest declares, labelled as such.
                'slug' => $trust->result?->identity?->slug ?? $trust->declared?->slug,
                'version' => $trust->result?->identity?->version ?? $trust->declared?->version,
            ];
            $this->data['override_confirm'] = false;

            return $result;
        }

        $this->pendingOverride = null;
        $this->data['override_confirm'] = false;
        Storage::disk('local')->delete(array_values(array_filter([$zipPath, $attestationPath])));

        return $result;
    }

    protected function trustNotificationBody(InstallResult $result): string
    {
        $trust = $result->trust;
        if ($trust === null || $trust->result === null) {
            return $result->message;
        }

        return $result->message.' ('.$trust->result->classification->value.': '.$trust->result->reason.')';
    }

    private function pendingOverrideSummary(): string
    {
        $p = $this->pendingOverride;
        if ($p === null) {
            return '';
        }

        return tn_trans('Classification').': '.$p['classification'].' ('.$p['reason'].'). '
            .($p['slug'] !== null ? tn_trans('Declared package (unverified)').': '.mb_strimwidth($p['slug'].' '.($p['version'] ?? ''), 0, 120, '…').'. ' : '')
            .'SHA-256: '.$p['sha256'];
    }

    private function trustUploadPath(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = reset($value) ?: null;
        }

        return is_string($value) && $value !== '' ? $value : null;
    }
}
