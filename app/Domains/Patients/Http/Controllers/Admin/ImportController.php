<?php

namespace App\Domains\Patients\Http\Controllers\Admin;

use App\Domains\Auth\Models\User;
use App\Domains\Core\Models\Center;
use App\Domains\Patients\Http\Resources\ImportBatchResource;
use App\Domains\Patients\Http\Resources\ImportRowResource;
use App\Domains\Patients\Import\CreateImportBatchAction;
use App\Domains\Patients\Import\ImportAnalyzer;
use App\Domains\Patients\Import\ImportAnnotator;
use App\Domains\Patients\Import\ImportCommitter;
use App\Domains\Patients\Import\ImportTemplateBuilder;
use App\Domains\Patients\Import\UndoImportAction;
use App\Domains\Patients\Models\ImportBatch;
use App\Domains\Patients\Models\ImportRow;
use App\Domains\Patients\Notifications\ImportReviewedNotification;
use App\Domains\Patients\Notifications\ImportSubmittedNotification;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * Bulk import of patients, treatments and sessions for one center — see
 * App\Domains\Patients\Import for the engine and CLAUDE.md "Import en
 * masse" for the flow (upload → preview → direct import, or approval by
 * the manager).
 */
class ImportController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', ImportBatch::class);

        /** @var User $user */
        $user = $request->user();
        $centerId = getPermissionsTeamId();

        $batches = ImportBatch::query()
            ->with(['center', 'createdBy'])
            ->when(! $user->isGlobalAdmin(), fn ($query) => $query
                ->where('center_id', $centerId)
                ->when(! $user->can('imports.approve'), fn ($query) => $query->where('created_by', $user->id)))
            ->latest()
            ->paginate(20)
            ->withQueryString();

        return Inertia::render('Admin/Imports/Index', [
            'batches' => ImportBatchResource::collection($batches),
            'centers' => $user->isGlobalAdmin() ? Center::query()->orderBy('name')->get(['id', 'name']) : [],
            'can' => [
                'create' => Gate::allows('create', ImportBatch::class),
                'direct' => $user->isGlobalAdmin() || $user->can('imports.direct'),
            ],
        ]);
    }

    /** The workbook to fill, for the active center (or the chosen one, for an admin). */
    public function template(Request $request, ImportTemplateBuilder $builder): BinaryFileResponse
    {
        Gate::authorize('create', ImportBatch::class);

        $center = $this->targetCenter($request);

        return response()->download($builder->build($center), $builder->fileName($center))->deleteFileAfterSend();
    }

    public function store(Request $request, CreateImportBatchAction $createBatch): RedirectResponse
    {
        Gate::authorize('create', ImportBatch::class);

        $request->validate([
            'file' => ['required', 'file', 'max:10240', 'extensions:xlsx,xls,ods'],
            'center_id' => $request->user()->isGlobalAdmin() ? ['required', 'integer', 'exists:centers,id'] : ['prohibited'],
        ]);

        $batch = $createBatch($request->file('file'), $this->targetCenter($request), $request->user());

        return redirect()->route('admin.imports.show', $batch);
    }

    public function show(ImportBatch $batch, UndoImportAction $undo): Response
    {
        Gate::authorize('view', $batch);

        $rows = $batch->rows()
            ->with('duplicatePatient')
            ->orderByRaw("case sheet when 'patients' then 1 when 'treatments' then 2 else 3 end")
            ->orderBy('row_number')
            ->get()
            ->filter(fn (ImportRow $row) => ($row->errors ?? []) !== [] || ($row->warnings ?? []) !== [] || $row->duplicate_patient_id !== null)
            ->values();

        $batch->load(['center', 'createdBy', 'reviewedBy', 'importedBy']);

        return Inertia::render('Admin/Imports/Show', [
            'batch' => new ImportBatchResource($batch),
            'rows' => ImportRowResource::collection($rows),
            'can' => [
                'update' => Gate::allows('update', $batch),
                'direct' => Gate::allows('importDirectly', $batch),
                'submit' => Gate::allows('submit', $batch) && ! Gate::allows('importDirectly', $batch),
                'approve' => Gate::allows('approve', $batch),
                'undo' => Gate::allows('undo', $batch) && $undo->canUndo($batch),
                'delete' => Gate::allows('update', $batch),
            ],
        ]);
    }

    /** Create / skip / link, for one or several probable duplicates. */
    public function decide(Request $request, ImportBatch $batch, ImportAnalyzer $analyzer): RedirectResponse
    {
        Gate::authorize('update', $batch);

        $validated = $request->validate([
            'decisions' => ['required', 'array'],
            'decisions.*' => ['nullable', Rule::in(['create', 'skip', 'link'])],
        ]);

        $rows = $batch->rows()->where('sheet', 'patients')->whereNotNull('duplicate_patient_id')
            ->whereIn('id', array_keys($validated['decisions']))->get();

        foreach ($rows as $row) {
            $row->update(['decision' => $validated['decisions'][$row->id]]);
        }

        $analyzer->analyze($batch);

        return back();
    }

    public function commit(Request $request, ImportBatch $batch, ImportCommitter $committer): RedirectResponse
    {
        Gate::authorize('importDirectly', $batch);

        if (! $committer->commit($batch, $request->user())) {
            return back()->with('error', __('imports.flash.not_ready'));
        }

        return redirect()->route('admin.imports.show', $batch)->with('success', __('imports.flash.imported'));
    }

    public function submit(ImportBatch $batch, ImportAnalyzer $analyzer): RedirectResponse
    {
        Gate::authorize('submit', $batch);

        $analyzer->analyze($batch);

        if (! ImportAnalyzer::isReady($batch->refresh())) {
            return back()->with('error', __('imports.flash.not_ready'));
        }

        $batch->update(['status' => ImportBatch::STATUS_PENDING]);

        $managers = User::query()
            ->whereIn('id', DB::table('model_has_roles')
                ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
                ->where('roles.name', 'manager')
                ->where('model_has_roles.team_id', $batch->center_id)
                ->where('model_has_roles.model_type', (new User)->getMorphClass())
                ->select('model_has_roles.model_id'))
            ->where('is_active', true)
            ->get();

        $this->notifySafely($managers, new ImportSubmittedNotification($batch));

        return back()->with('success', __('imports.flash.submitted'));
    }

    public function approve(Request $request, ImportBatch $batch, ImportCommitter $committer): RedirectResponse
    {
        Gate::authorize('approve', $batch);

        if (! $committer->commit($batch, $request->user())) {
            return back()->with('error', __('imports.flash.not_ready'));
        }

        $batch->update(['reviewed_by' => $request->user()->id, 'reviewed_at' => now()]);
        $this->notifySafely($batch->createdBy, new ImportReviewedNotification($batch, approved: true));

        return back()->with('success', __('imports.flash.imported'));
    }

    public function reject(Request $request, ImportBatch $batch): RedirectResponse
    {
        Gate::authorize('approve', $batch);

        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:2000']]);

        $batch->update([
            'status' => ImportBatch::STATUS_REJECTED,
            'rejection_reason' => $validated['reason'] ?? null,
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
        ]);

        $this->notifySafely($batch->createdBy, new ImportReviewedNotification($batch, approved: false));

        return back()->with('success', __('imports.flash.rejected'));
    }

    public function undo(ImportBatch $batch, UndoImportAction $undo): RedirectResponse
    {
        Gate::authorize('undo', $batch);

        if (! $undo($batch)) {
            return back()->with('error', __('imports.flash.cannot_undo'));
        }

        return back()->with('success', __('imports.flash.undone'));
    }

    /** The uploaded file with each problem marked on its cell. */
    public function annotated(ImportBatch $batch, ImportAnnotator $annotator): BinaryFileResponse
    {
        Gate::authorize('view', $batch);

        $path = $annotator->build($batch);
        abort_if($path === null, 404);

        return response()->download($path, $annotator->fileName($batch))->deleteFileAfterSend();
    }

    public function destroy(ImportBatch $batch): RedirectResponse
    {
        Gate::authorize('update', $batch);

        $batch->delete();

        return redirect()->route('admin.imports.index');
    }

    private function targetCenter(Request $request): Center
    {
        $centerId = $request->user()->isGlobalAdmin() ? $request->integer('center_id') : getPermissionsTeamId();

        return Center::query()->findOrFail($centerId);
    }

    /**
     * A notification that fails (mail server down) must never undo or
     * hide what was just done — same rule as UserController::store().
     * One recipient at a time, so one failure doesn't skip the others.
     *
     * @param  iterable<User>|User|null  $notifiables
     */
    private function notifySafely(iterable|User|null $notifiables, object $notification): void
    {
        foreach ($notifiables instanceof User ? [$notifiables] : ($notifiables ?? []) as $notifiable) {
            try {
                Notification::send($notifiable, $notification);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
