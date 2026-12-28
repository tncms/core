<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Filament\Admin\Concerns;

use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;

/**
 * Security hardening.
 *
 * Filament's built-in actions (EditAction, DeleteAction, DeleteBulkAction, ViewAction, CreateAction)
 * authorize through Resource::get*AuthorizationResponse(), which consults model policies, not the
 * resource's canX() overrides. Core registers no model policies (RBAC is cms_can()), so without this
 * trait those actions are allowed for anyone who can open the page.
 *
 * This trait routes those authorization responses to the resource's own canX() methods, so the
 * permission contract declared on the resource is the single authority for page access AND actions.
 */
trait AuthorizesActionsThroughResourceAbilities
{
    /**
     * Terminating defaults. Filament's own canView()/canDeleteAny() call back into the
     * get*AuthorizationResponse() methods overridden below, which would recurse. A resource
     * that declares its own canView()/canDeleteAny() overrides these (class methods win).
     */
    public static function canView(Model $record): bool
    {
        return static::canViewAny();
    }

    /** Bulk delete is opt-in: resources that offer it declare their own canDeleteAny(). */
    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function getViewAnyAuthorizationResponse(): Response
    {
        return static::canViewAny() ? Response::allow() : Response::deny();
    }

    public static function getCreateAuthorizationResponse(): Response
    {
        return static::canCreate() ? Response::allow() : Response::deny();
    }

    public static function getViewAuthorizationResponse(Model $record): Response
    {
        return static::canView($record) ? Response::allow() : Response::deny();
    }

    public static function getEditAuthorizationResponse(Model $record): Response
    {
        return static::canEdit($record) ? Response::allow() : Response::deny();
    }

    public static function getDeleteAuthorizationResponse(Model $record): Response
    {
        return static::canDelete($record) ? Response::allow() : Response::deny();
    }

    public static function getDeleteAnyAuthorizationResponse(): Response
    {
        return static::canDeleteAny() ? Response::allow() : Response::deny();
    }
}
