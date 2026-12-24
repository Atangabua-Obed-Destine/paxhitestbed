<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Support\OwnRecord;
use App\Support\ProtectedAccount;
use App\Support\RightsCatalogue;
use App\User;
use Flasher\Laravel\Facade\Flasher;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Roles, and the rights each one gives.
 *
 * What the rights are called and where they are shown comes from
 * App\Support\RightsCatalogue. One screen (role/form) serves to see, change,
 * copy and create a role.
 */
class RoleController extends Controller
{
    protected $title, $route, $view, $path, $access;

    /** Has every right by its nature (AuthServiceProvider), so there is nothing to tick. */
    private const EVERYTHING = 'Super Admin';

    /** The program looks for these by name: renamed, they would stop working. */
    private const NAME_FIXED = ['Super Admin', 'Admin', 'HOD'];

    /** Roles the program is built around; never deleted. */
    private const KEPT = ['super-admin', 'admin', 'accountant', 'librarian', 'receptionist', 'teacher', 'hod'];

    public function __construct()
    {
        // Module Data
        $this->title     = trans_choice('module_role', 1);
        $this->route     = 'admin.role';
        $this->view      = 'admin.role';
        $this->path      = 'role';
        $this->access    = 'role';


        $this->middleware('permission:'.$this->access.'-view|'.$this->access.'-create|'.$this->access.'-edit|'.$this->access.'-delete', ['only' => ['index','show']]);
        $this->middleware('permission:'.$this->access.'-create', ['only' => ['create','store']]);
        $this->middleware('permission:'.$this->access.'-edit', ['only' => ['edit','update']]);
        $this->middleware('permission:'.$this->access.'-delete', ['only' => ['destroy']]);
    }

    /** The roles, and who can do what. */
    public function index()
    {
        $areas = RightsCatalogue::areas();
        $total = $areas->sum(fn ($a) => count($a['ids']));
        $held = $this->heldByRole();
        $people = $this->peopleByRole();

        $roles = Role::orderBy('id')->get()->map(function (Role $role) use ($areas, $total, $held, $people) {
            $all = $role->name === self::EVERYTHING;
            $has = $held[$role->id] ?? [];
            $covers = $areas->map(fn ($a) => ['label' => $a['label'], 'n' => $all ? count($a['ids']) : count(array_filter($a['ids'], fn ($id) => isset($has[$id]))), 'of' => count($a['ids'])])
                ->filter(fn ($a) => $a['n'])->sortByDesc(fn ($a) => $a['n'] / $a['of'])->values();
            $who = $people->get($role->id, collect());

            return (object) [
                'id' => $role->id, 'name' => $role->name, 'slug' => $role->slug, 'all' => $all,
                'rights' => $all ? $total : $covers->sum('n'), 'covers' => $covers, 'people' => $who,
                'deletable' => $who->isEmpty() && !$this->isKept($role),
            ];
        });

        // "Who can do what": every tick of the role screen, with the roles that have it.
        $rights = $areas->flatMap(function ($area) use ($roles, $held) {
            return collect($area['items'])->flatMap(function ($item) use ($area, $roles, $held) {
                $ticks = collect($item['cells'])->map(fn ($ids, $column) => ['label' => __(RightsCatalogue::COLUMNS[$column]), 'ids' => $ids])
                    ->values()->concat($item['also']);

                return $ticks->map(fn ($t) => [
                    'area' => $area['label'], 'item' => $item['label'], 'what' => $t['label'],
                    'roles' => $roles->filter(fn ($r) => $r->all || array_intersect_key($held[$r->id] ?? [], array_flip($t['ids'])))->pluck('id')->values(),
                ]);
            });
        })->values();

        return view($this->view.'.index', [
            'title' => $this->title, 'route' => $this->route, 'path' => $this->path, 'access' => $this->access,
            'roles' => $roles, 'total' => $total, 'rights' => $rights,
        ]);
    }

    /** A new role, empty or started from another one. */
    public function create(Request $request)
    {
        $from = $request->filled('from') ? Role::findOrFail((int) $request->query('from')) : null;

        return $this->form(null, 'create', $from);
    }

    public function store(Request $request)
    {
        $request->validate(['name' => ['required', 'string', 'max:100', Rule::unique('roles', 'name')]]);
        $rights = $this->asked($request);

        $this->mayGive($rights);

        $role = DB::transaction(function () use ($request, $rights) {
            $role = Role::create(['name' => trim($request->input('name')), 'slug' => Str::slug($request->input('name'), '-')]);
            $role->syncPermissions(Permission::whereIn('id', $rights)->get());
            $this->record($role, 'created', [], $rights);

            return $role;
        });

        Flasher::addSuccess(__('msg_created_successfully'), __('msg_success'));

        return redirect()->route($this->route.'.edit', $role->id);
    }

    /** The same screen, with nothing to tick. */
    public function show($id)
    {
        return $this->form(Role::findOrFail($id), 'show');
    }

    public function edit($id)
    {
        $role = Role::findOrFail($id);

        if ($role->name === self::EVERYTHING) {
            return redirect()->route($this->route.'.show', $role->id);
        }

        if (OwnRecord::holdsRole($role->id)) {
            Flasher::addError(OwnRecord::roleMessage(), __('msg_error'));

            return redirect()->route($this->route.'.show', $role->id);
        }

        return $this->form($role, 'edit');
    }

    public function update(Request $request, $id)
    {
        $role = Role::findOrFail($id);
        abort_if($role->name === self::EVERYTHING, 403);

        // Their own rights: nothing is saved, the name included
        if (OwnRecord::holdsRole($role->id)) {
            Flasher::addError(OwnRecord::roleMessage(), __('msg_error'));

            return redirect()->route($this->route.'.show', $role->id);
        }

        $request->validate(['name' => ['required', 'string', 'max:100', Rule::unique('roles', 'name')->ignore($role->id)]]);

        $name = trim($request->input('name'));
        if (in_array($role->name, self::NAME_FIXED, true) && $name !== $role->name) {
            throw ValidationException::withMessages(['name' => __('The program looks for this role by its name, so it cannot be renamed.')]);
        }

        $rights = $this->asked($request);

        $refused = DB::transaction(function () use ($request, $role, $name, $rights) {
            $before = $this->idsOf($role, true);

            // The page shows what the role had when it was opened. Somebody who
            // saved in between would have their work undone without a word.
            if ($request->filled('seen') && $request->input('seen') !== $this->fingerprint($before)) {
                return true;
            }

            // Rights no page asks for are not on the screen; the role keeps them.
            $kept = array_values(array_intersect($before, RightsCatalogue::unusedIds()));
            $after = array_values(array_unique(array_merge($rights, $kept)));
            $this->mayGive(array_diff($after, $before));

            $was = $role->name;
            if ($name !== $was) {
                $role->name = $name;
                $role->save();
            }
            $role->syncPermissions(Permission::whereIn('id', $after)->get());

            $added = array_values(array_diff($after, $before));
            $removed = array_values(array_diff($before, $after));
            if ($added || $removed || $name !== $was) {
                $this->record($role, 'updated', $removed, $added, $was);
            }

            return false;
        });

        if ($refused) {
            return redirect()->route($this->route.'.edit', $role->id)
                ->withErrors(['name' => __('Somebody else changed this role while you had it open. Nothing was saved. This is how it is now: make your changes again.')]);
        }

        Flasher::addSuccess(__('msg_updated_successfully'), __('msg_success'));

        return redirect()->route($this->route.'.edit', $role->id);
    }

    public function destroy($id)
    {
        $role = Role::findOrFail($id);

        if ($this->isKept($role)) {
            Flasher::addError(__('The program is built around this role, so it cannot be deleted.'), __('msg_error'));
        } elseif (OwnRecord::holdsRole($role->id)) {
            Flasher::addError(OwnRecord::roleMessage(), __('msg_error'));
        } elseif (DB::table('model_has_roles')->where('role_id', $role->id)->exists()) {
            // Deleting it would take the rights from these people without a word.
            Flasher::addError(__('People still have this role. Give them another one first.'), __('msg_error'));
        } else {
            $this->record($role, 'deleted', $this->idsOf($role), []);
            // Through the model, so the rights kept in memory are forgotten too.
            $role->delete();
            Flasher::addSuccess(__('msg_deleted_successfully'), __('msg_success'));
        }

        return redirect()->route($this->route.'.index');
    }

    private function form(?Role $role, string $mode, ?Role $from = null)
    {
        $source = $role ?? $from;
        $all = $source && $source->name === self::EVERYTHING;
        $areas = RightsCatalogue::areas();
        $shown = $areas->pluck('ids')->flatten()->all();
        $ids = $source ? $this->idsOf($source) : [];
        $givable = $mode === 'show' ? null : $this->givable();
        $leftOut = 0;
        if ($from && $givable !== null) {
            // A copy starts with the rights this person may give; the page says how many were left out.
            $copy = $all ? $shown : array_intersect($ids, $shown);
            $leftOut = count(array_diff($copy, $givable));
            $ids = array_values(array_intersect($copy, $givable));
            $all = false;
        }

        return view($this->view.'.form', [
            'title' => $this->title, 'route' => $this->route, 'path' => $this->path, 'access' => $this->access,
            'role' => $role, 'mode' => $mode, 'from' => $from, 'all' => $all, 'areas' => $areas,
            'has' => array_values($all ? $shown : array_intersect($ids, $shown)),
            'seen' => $role ? $this->fingerprint($ids) : null,
            'givable' => $givable, 'leftOut' => $leftOut,
            'nameFixed' => $role && in_array($role->name, self::NAME_FIXED, true),
            'people' => $role ? $this->peopleByRole()->get($role->id, collect()) : collect(),
            'roles' => $mode === 'create' ? Role::orderBy('name')->get(['id', 'name']) : collect(),
            'last' => $role ? AuditLog::with('user')->where('auditable_type', Role::class)->where('auditable_id', $role->id)->latest('id')->first() : null,
        ]);
    }

    /** The rights this person may add to a role: their own. Null for a Super Admin, who may add any. */
    private function givable(): ?array
    {
        $actor = auth()->guard('web')->user();

        return ProtectedAccount::isSuper($actor) ? null : $actor->getAllPermissions()->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** Nobody hands out a right they do not have: a role could be made that opens everything. */
    private function mayGive(array $adding): void
    {
        $givable = $this->givable();
        $not = $givable === null ? [] : array_values(array_diff($adding, $givable));
        if ($not === []) {
            return;
        }

        $names = RightsCatalogue::names();
        $say = array_values(array_unique(array_map(fn ($id) => $names[$id]['label'] ?? '#' . $id, $not)));
        $more = count($say) - 5;
        throw ValidationException::withMessages(['name' => __('You cannot give a right you do not have yourself: :rights. Nothing was saved. Ask a Super Admin for these.', [
            'rights' => implode(', ', array_slice($say, 0, 5)) . ($more > 0 ? ' ' . __('and :n more', ['n' => $more]) : ''),
        ])]);
    }

    /** The rights ticked: one field, since PHP silently drops fields past a thousand. @return array<int> */
    private function asked(Request $request): array
    {
        $ids = array_filter(array_map('intval', explode(',', (string) $request->input('rights', ''))));

        return Permission::whereIn('id', $ids)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return array<int> */
    private function idsOf(Role $role, bool $lock = false): array
    {
        return DB::table('role_has_permissions')->where('role_id', $role->id)
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->orderBy('permission_id')->pluck('permission_id')->map(fn ($id) => (int) $id)->all();
    }

    private function fingerprint(array $ids): string
    {
        sort($ids);

        return md5(implode(',', $ids));
    }

    /** role id => [permission id => true] */
    private function heldByRole(): array
    {
        $held = [];
        foreach (DB::table('role_has_permissions')->get(['role_id', 'permission_id']) as $row) {
            $held[$row->role_id][$row->permission_id] = true;
        }

        return $held;
    }

    /** role id => the working staff who have it */
    private function peopleByRole(): Collection
    {
        return User::with('roles:id')->whereHas('roles')->orderByDesc('status')->orderBy('first_name')->orderBy('last_name')
            ->get(['id', 'first_name', 'last_name', 'staff_id', 'status'])
            ->flatMap(fn ($u) => $u->roles->map(fn ($r) => ['role' => $r->id, 'user' => $u]))
            ->groupBy('role')->map(fn ($rows) => $rows->pluck('user'));
    }

    private function isKept(Role $role): bool
    {
        return in_array($role->slug, self::KEPT, true) || in_array($role->name, self::NAME_FIXED, true);
    }

    /** In the audit trail: who changed the role, and which rights came or went. */
    private function record(Role $role, string $event, array $removed, array $added, ?string $was = null): void
    {
        $names = RightsCatalogue::names();
        $say = fn (array $ids) => array_values(array_unique(array_map(fn ($id) => $names[$id]['label'] ?? '#' . $id, $ids)));

        $old = array_filter(['name' => $was !== null && $was !== $role->name ? $was : null, 'rights removed' => $say($removed)]);
        $new = array_filter(['name' => $was !== null && $was !== $role->name ? $role->name : null, 'rights added' => $say($added)]);

        AuditLog::create([
            'user_id' => Auth::guard('web')->id(),
            'user_type' => User::class,
            'event' => $event,
            'auditable_type' => Role::class,
            'auditable_id' => $role->id,
            'old_values' => $old ?: null,
            'new_values' => $new ?: null,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
            'url' => request()->fullUrl(),
            'description' => "Role {$role->name} {$event}: " . count($say($added)) . ' rights added, ' . count($say($removed)) . ' removed',
        ]);
    }
}
