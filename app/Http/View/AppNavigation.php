<?php

declare(strict_types=1);

namespace App\Http\View;

use App\Domain\Identity\Branding\BrandResolver;
use App\Domain\Identity\Enums\WorkspacePermission;
use App\Domain\Identity\Models\Workspace;
use App\Domain\Identity\Models\WorkspaceMembership;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * What the signed-in chrome shows: the product name, the person's workspaces, which one they
 * are in, and the sections of it they may open.
 *
 * Everything here is derived from membership rows, exactly as the policy is, so a link the
 * chrome offers is a page the person can open. A section is listed only when its route is
 * registered, so the chrome never points at a screen this build does not have.
 *
 * The current workspace is the one in the URL when there is one, and otherwise the one the
 * person last opened (kept in the session). It is a convenience for navigation only: every
 * workspace route still resolves and authorizes its own workspace, so a stale or forged
 * session value can do nothing but choose which of the person's own workspaces is highlighted.
 */
final class AppNavigation
{
    public const SESSION_KEY = 'esign.current_workspace';

    /**
     * The sections of a workspace, in the order the navbar shows them: route name, label, and
     * the permission that admits somebody to it.
     *
     * @var list<array{route: string, label: string, permission: WorkspacePermission}>
     */
    private const SECTIONS = [
        ['route' => 'agreements.index', 'label' => 'Agreements', 'permission' => WorkspacePermission::View],
        ['route' => 'contracts.index', 'label' => 'Contracts', 'permission' => WorkspacePermission::View],
        ['route' => 'templates.index', 'label' => 'Templates', 'permission' => WorkspacePermission::View],
        ['route' => 'members.index', 'label' => 'Members', 'permission' => WorkspacePermission::ManageMembers],
        ['route' => 'connected-agents.index', 'label' => 'Agents', 'permission' => WorkspacePermission::View],
        ['route' => 'workspace-settings.edit', 'label' => 'Settings', 'permission' => WorkspacePermission::Update],
    ];

    /**
     * @return array{
     *     productName: string,
     *     authenticated: bool,
     *     userName: string|null,
     *     logoutUrl: string|null,
     *     workspaces: list<array{publicId: string, name: string, homeUrl: string}>,
     *     current: array{publicId: string, name: string, logoUrl: string|null, links: list<array{label: string, url: string, active: bool}>}|null
     * }
     */
    public static function for(Request $request): array
    {
        $user = $request->user();
        $productName = (string) config('app.name');

        if (! $user instanceof User) {
            return [
                'productName' => $productName,
                'authenticated' => false,
                'userName' => null,
                'logoutUrl' => null,
                'workspaces' => [],
                'current' => null,
            ];
        }

        $memberships = WorkspaceMembership::query()
            ->with('workspace')
            ->where('user_id', $user->getKey())
            ->get()
            ->filter(fn (WorkspaceMembership $membership): bool => $membership->workspace !== null)
            ->sortBy(fn (WorkspaceMembership $membership): string => mb_strtolower((string) $membership->workspace?->name))
            ->values();

        $current = self::currentMembership($request, $memberships->all());

        $currentSection = $request->route()?->getName();

        return [
            'productName' => $productName,
            'authenticated' => true,
            'userName' => $user->name,
            'logoutUrl' => Route::has('logout') ? route('logout') : null,
            'workspaces' => $memberships->map(fn (WorkspaceMembership $membership): array => [
                'publicId' => (string) $membership->workspace?->public_id,
                'name' => (string) $membership->workspace?->name,
                'homeUrl' => self::homeUrl($membership),
            ])->all(),
            'current' => $current === null ? null : [
                'publicId' => (string) $current->workspace?->public_id,
                'name' => (string) $current->workspace?->name,
                'logoUrl' => app(BrandResolver::class)->forWorkspace($current->workspace)->logoUrl,
                'links' => array_map(
                    static fn (array $section): array => [
                        'label' => $section['label'],
                        'url' => route($section['route'], ['workspace' => (string) $current->workspace?->public_id]),
                        'active' => is_string($currentSection) && self::sectionOf($currentSection) === self::sectionOf($section['route']),
                    ],
                    self::sectionsFor($current),
                ),
            ],
        ];
    }

    /**
     * Where opening a workspace takes somebody: its first section they may see, or the
     * workspace list when this build has none they may open.
     */
    public static function homeUrl(WorkspaceMembership $membership): string
    {
        $first = self::sectionsFor($membership)[0] ?? null;

        return $first === null
            ? route('dashboard')
            : route($first['route'], ['workspace' => (string) $membership->workspace?->public_id]);
    }

    /**
     * @return list<array{route: string, label: string, permission: WorkspacePermission}>
     */
    private static function sectionsFor(WorkspaceMembership $membership): array
    {
        return array_values(array_filter(
            self::SECTIONS,
            static fn (array $section): bool => Route::has($section['route'])
                && $membership->role->can($section['permission']),
        ));
    }

    /**
     * @param  list<WorkspaceMembership>  $memberships
     */
    private static function currentMembership(Request $request, array $memberships): ?WorkspaceMembership
    {
        $fromRoute = $request->route('workspace');
        $publicId = match (true) {
            $fromRoute instanceof Workspace => $fromRoute->public_id,
            is_string($fromRoute) => $fromRoute,
            default => null,
        };

        $remembered = $request->hasSession() ? $request->session()->get(self::SESSION_KEY) : null;

        foreach ([$publicId, $remembered] as $candidate) {
            if (! is_string($candidate) || $candidate === '') {
                continue;
            }

            foreach ($memberships as $membership) {
                if ($membership->workspace?->public_id === $candidate) {
                    if ($candidate === $publicId && $request->hasSession()) {
                        $request->session()->put(self::SESSION_KEY, $candidate);
                    }

                    return $membership;
                }
            }
        }

        return count($memberships) === 1 ? $memberships[0] : null;
    }

    /**
     * `agreements.show` and `agreements.index` are the same section; so are `members.index`
     * and anything else under `members.`.
     */
    private static function sectionOf(string $routeName): string
    {
        return explode('.', $routeName)[0];
    }
}
