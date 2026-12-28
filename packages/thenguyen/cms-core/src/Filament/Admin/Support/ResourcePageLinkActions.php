<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Filament\Admin\Support;

use Closure;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;

/**
 * Security hardening.
 *
 * Filament's built-in EditAction / CreateAction on a List page render as links to the resource's
 * edit/create page, but they still carry a modal form and a save handler (Model::update()/create()).
 * A forged Livewire call (mountAction + callMountedAction) can therefore save through that modal,
 * bypassing the Edit/Create page logic and the Core authorities it calls (ContentManager,
 * PrivilegedIdentityService, RoleDefinitionService, ...).
 *
 * These actions are plain links: same label, icon and URL, authorized by the resource's canX()
 * contract, and with no form and no handler, so there is nothing to submit.
 */
final class ResourcePageLinkActions
{
    /**
     * @param  class-string<\Filament\Resources\Resource>  $resource
     * @param  (Closure(Model): ?string)|null  $url  custom URL resolver (defaults to the resource edit page)
     */
    public static function edit(string $resource, ?Closure $url = null): Action
    {
        $url ??= static fn (Model $record): string => $resource::getUrl('edit', ['record' => $record]);

        return Action::make('edit')
            ->label(__('filament-actions::edit.single.label'))
            ->icon(Heroicon::PencilSquare)
            ->url($url)
            ->authorize(static fn (Model $record): bool => $resource::canEdit($record));
    }

    /**
     * @param  class-string<\Filament\Resources\Resource>  $resource
     */
    public static function create(string $resource, ?string $label = null): Action
    {
        return Action::make('create')
            ->label($label ?? __('filament-actions::create.single.label', ['label' => $resource::getModelLabel()]))
            ->url($resource::getUrl('create'))
            ->authorize(static fn (): bool => $resource::canCreate());
    }
}
