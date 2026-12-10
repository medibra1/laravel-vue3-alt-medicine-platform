<?php

use App\Domains\Auth\Models\User;
use App\Domains\Core\Models\Center;
use App\Domains\Core\Support\Modules;
use App\Domains\Patients\Import\ImportTemplateBuilder;
use App\Domains\Patients\Models\CareCategory;
use App\Domains\Patients\Models\CareItem;
use App\Domains\Patients\Models\Disease;
use App\Domains\Patients\Models\ImportBatch;
use App\Domains\Patients\Models\ImportRow;
use App\Domains\Patients\Models\Patient;
use App\Domains\Patients\Models\Treatment;
use App\Domains\Patients\Notifications\ImportReviewedNotification;
use App\Domains\Patients\Notifications\ImportSubmittedNotification;
use App\Domains\Practitioners\Models\Practitioner;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * A workbook built from plain arrays: sheet title => rows (first row =
 * headers). Cells are written as text, like a user typing.
 *
 * @param  array<string, array<int, array<int, string|null>>>  $sheets
 */
// Bulk import is switched off for the whole app by default.
beforeEach(fn () => Modules::setGloballyEnabled(Modules::all()));

function importFile(array $sheets, ?int $metaCenterId = null): UploadedFile
{
    $spreadsheet = new Spreadsheet;
    $spreadsheet->removeSheetByIndex(0);

    foreach ($sheets as $title => $rows) {
        $worksheet = new Worksheet($spreadsheet, $title);
        $spreadsheet->addSheet($worksheet);

        foreach ($rows as $rowIndex => $values) {
            foreach ($values as $columnIndex => $value) {
                if ($value !== null) {
                    $worksheet->setCellValueExplicit([$columnIndex + 1, $rowIndex + 1], $value, DataType::TYPE_STRING);
                }
            }
        }
    }

    if ($metaCenterId !== null) {
        $meta = new Worksheet($spreadsheet, ImportTemplateBuilder::META_SHEET);
        $spreadsheet->addSheet($meta);
        $meta->fromArray([['center_id', $metaCenterId]]);
    }

    $path = tempnam(sys_get_temp_dir(), 'import-test-').'.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    return new UploadedFile($path, 'import.xlsx', null, null, true);
}

/**
 * A center with one practitioner, two diseases (101, 102) and one care
 * item (general-001).
 *
 * @return array{center: Center, practitioner: Practitioner, flu: Disease, cold: Disease, care: CareItem}
 */
function importSetup(): array
{
    $center = Center::factory()->create();
    $practitioner = Practitioner::factory()->create(['center_id' => $center->id, 'matricule' => '007']);
    $category = CareCategory::factory()->create(['code' => 'general']);

    return [
        'center' => $center,
        'practitioner' => $practitioner->refresh(),
        'flu' => Disease::factory()->create(['code' => '101']),
        'cold' => Disease::factory()->create(['code' => '102']),
        'care' => CareItem::factory()->create(['care_category_id' => $category->id, 'code' => '001']),
    ];
}

/** @return array<int, string> */
function patientHeaders(): array
{
    return ['Réf patient', 'Nom', 'Prénom', 'Genre', 'Téléphone', 'Ville'];
}

/** @return array<int, string> */
function treatmentHeaders(): array
{
    return ['Réf traitement', 'Patient', 'Praticien', 'Date de début', 'Maladies suivies', 'Maladies non suivies', 'Statut', 'Motif de clôture'];
}

/** @return array<int, string> */
function sessionHeaders(): array
{
    return ['Réf traitement', 'Date', 'Durée (min)', 'Modalité', 'Soins', 'Suivi des maladies'];
}

function uploadImport(User $user, UploadedFile $file, ?Center $center = null): ImportBatch
{
    test()->actingAs($user)
        ->post(route('admin.imports.store'), array_filter(['file' => $file, 'center_id' => $center?->id]))
        ->assertRedirect();

    return ImportBatch::query()->latest('id')->firstOrFail();
}

/** @return array<int, string> */
function errorKeys(ImportBatch $batch): array
{
    return $batch->rows()->get()->flatMap(fn (ImportRow $row) => collect($row->errors)->pluck('key'))->all();
}

test('the template is generated for the active center, with its codes and a hidden center marker', function () {
    $setup = importSetup();
    $manager = actingAsManagerOf($setup['center']);

    $response = $this->actingAs($manager)->get(route('admin.imports.template'));

    $response->assertOk();
    $spreadsheet = IOFactory::load($response->baseResponse->getFile()->getPathname());

    expect($spreadsheet->getSheetNames())->toContain('Patients', 'Traitements', 'Séances', 'Listes', 'Aide');
    expect($spreadsheet->getSheetByName(ImportTemplateBuilder::META_SHEET)->getCell('B1')->getValue())->toBe($setup['center']->id);
    expect($spreadsheet->getSheetByName('Patients')->getCell('B1')->getValue())->toBe('Nom *');

    $lists = $spreadsheet->getSheetByName('Listes');
    $values = collect($lists->toArray())->flatten()->filter()->all();
    expect($values)->toContain($setup['practitioner']->full_code, '101', 'general-001');
});

test('a filled template is imported in one go: patient, treatment, sessions', function () {
    $setup = importSetup();
    $manager = actingAsManagerOf($setup['center']);

    $template = $this->actingAs($manager)->get(route('admin.imports.template'))->assertOk()->baseResponse->getFile()->getPathname();
    $spreadsheet = IOFactory::load($template);
    $spreadsheet->getSheetByName('Patients')->fromArray([['P1', 'Diallo', 'Awa', 'Femme', '0700000001', 'Abidjan']], null, 'A2');
    $spreadsheet->getSheetByName('Traitements')->fromArray([['T1', 'P1', $setup['practitioner']->full_code, '05/01/2026', '101', '102', 'En cours']], null, 'A2');
    $spreadsheet->getSheetByName('Séances')->fromArray([
        ['T1', '05/01/2026', '45', 'Présentiel', 'general-001', '101=60%'],
        // A percentage is a final outcome (Treatment::hasUnresolvedDiseases()):
        // the later "ongoing" keeps the treatment open.
        ['T1', '20/01/2026', '30', 'À distance', '', '101=En cours'],
    ], null, 'A2');
    $path = tempnam(sys_get_temp_dir(), 'filled-').'.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    $batch = uploadImport($manager, new UploadedFile($path, 'centre.xlsx', null, null, true));

    expect(errorKeys($batch))->toBe([]);
    expect($batch->summary['create'])->toMatchArray(['patients' => 1, 'treatments' => 1, 'sessions' => 2]);

    $this->actingAs($manager)->post(route('admin.imports.commit', $batch))->assertRedirect(route('admin.imports.show', $batch));

    $patient = Patient::query()->where('import_batch_id', $batch->id)->firstOrFail();
    expect($patient->currentStatusName())->toBe('confirmed');
    expect($patient->patient_number)->toBe('0001');
    expect($patient->gender)->toBe('female');

    $treatment = $patient->treatments()->firstOrFail();
    expect($treatment->currentStatusName())->toBe('ongoing');
    expect($treatment->diseases()->wherePivot('actively_tracked', true)->pluck('code')->all())->toBe(['101']);
    expect($treatment->diseases()->wherePivot('actively_tracked', false)->pluck('code')->all())->toBe(['102']);

    // Most recent first (Treatment::sessions()).
    [$second, $first] = $treatment->sessions()->get()->all();
    expect($second->session_date->format('Y-m-d'))->toBe('2026-01-20');
    expect($second->modality)->toBe('remote');
    expect($first->careItems->pluck('id')->all())->toBe([$setup['care']->id]);
    expect($first->duration_minutes)->toBe(45);
    expect($first->diseaseProgress->first()->outcome_percentage)->toBe(60);
    expect($treatment->latestOutcomePerDisease()->get($setup['flu']->id)->outcome)->toBe('ongoing');

    expect($batch->refresh()->status)->toBe(ImportBatch::STATUS_IMPORTED);
});

test('headers and values are read tolerantly: other language, any order, synonyms', function () {
    $setup = importSetup();
    $manager = actingAsManagerOf($setup['center']);

    $batch = uploadImport($manager, importFile([
        'patients' => [
            ['City', 'last name', 'FIRST NAME', 'Sex', 'Tel', 'ref', 'Favourite colour'],
            ['Dakar', 'Ndiaye', 'Moussa', 'M', '+221 77 000 00 01', 'p-1', 'blue'],
        ],
        'Treatments' => [
            ['Treatment ref', 'Patient ref', 'Practitioner', 'Start date', 'Followed diseases'],
            ['t-1', 'P-1', '007', '2026-02-01', '101'],
        ],
    ]));

    expect(errorKeys($batch))->toBe([]);
    expect(collect($batch->layout['file_warnings'])->pluck('key')->all())->toBe(['imports.file.unknown_column']);

    $row = $batch->rows()->where('sheet', 'patients')->firstOrFail();
    expect($row->data)->toMatchArray(['gender' => 'male', 'city' => 'Dakar', 'last_name' => 'Ndiaye']);
});

test('file-level problems stop the import before any row is kept', function (callable $file, string $key) {
    $setup = importSetup();
    $manager = actingAsManagerOf($setup['center']);

    $batch = uploadImport($manager, $file($setup));

    expect(collect($batch->layout['file_errors'])->pluck('key')->all())->toContain($key);
    expect($batch->rows()->count())->toBe(0);
    expect($batch->summary['errors'])->toBeGreaterThan(0);
})->with([
    'missing required column' => [fn () => importFile(['Patients' => [['Réf patient', 'Nom'], ['P1', 'Diallo']]]), 'imports.file.missing_column'],
    'file of another center' => [fn () => importFile(['Patients' => [patientHeaders(), ['P1', 'Diallo', 'Awa', 'F', '0700000001', 'Abidjan']]], 999999), 'imports.file.other_center'],
    'no recognized sheet' => [fn () => importFile(['Feuil1' => [['a'], ['b']]]), 'imports.file.no_sheet'],
]);

test('row errors are reported with their sheet, row and column', function () {
    $setup = importSetup();
    $manager = actingAsManagerOf($setup['center']);
    $code = $setup['practitioner']->full_code;

    $batch = uploadImport($manager, importFile([
        'Patients' => [
            patientHeaders(),
            ['P1', 'Diallo', 'Awa', 'F', '0700000001', 'Abidjan'],
            ['P2', '', 'Moussa', 'X', '12', 'Bouaké'],
        ],
        'Traitements' => [
            treatmentHeaders(),
            ['T1', 'P1', '999', '01/02/2026', '101;555', null, null, null],
            ['T2', 'P1', $code, '01/02/2026', '101', null, 'Clôturé', null],
            ['T3', 'P9', $code, '01/02/2026', '101', null, null, null],
        ],
        'Séances' => [
            sessionHeaders(),
            ['T2', '15/01/2026', '30', null, null, '101=?'],
            ['T8', '15/02/2026', null, null, null, null],
        ],
    ]));

    $errors = $batch->rows()->get()->mapWithKeys(fn (ImportRow $row) => [
        "{$row->sheet}:{$row->row_number}" => collect($row->errors)->map(fn ($error) => "{$error['field']}:{$error['key']}")->all(),
    ]);

    expect($errors['patients:3'])->toContain('last_name:imports.errors.required', 'gender:imports.errors.invalid_value', 'phone:imports.errors.invalid_phone');
    expect($errors['treatments:2'])->toContain('practitioner:imports.errors.unknown_practitioner', 'diseases:imports.errors.unknown_disease');
    expect($errors['treatments:3'])->toContain('closure_reason:imports.errors.closure_reason_required');
    expect($errors['treatments:4'])->toContain('patient:imports.errors.unknown_patient');
    expect($errors['sessions:2'])->toContain('session_date:imports.errors.session_before_start', 'progress:imports.errors.invalid_progress');
    expect($errors['sessions:3'])->toContain('treatment:imports.errors.unknown_treatment');

    $this->actingAs($manager)->post(route('admin.imports.commit', $batch))->assertSessionHas('error');
    expect(Patient::query()->count())->toBe(0);
});

test('a patient cannot end up with two ongoing treatments, in the file or with the app', function () {
    $setup = importSetup();
    $manager = actingAsManagerOf($setup['center']);
    $code = $setup['practitioner']->full_code;

    $existing = Patient::factory()->create(['intake_center_id' => $setup['center']->id, 'patient_number' => '0042']);
    $ongoing = Treatment::factory()->create(['patient_id' => $existing->id, 'center_id' => $setup['center']->id]);
    $ongoing->start();

    $batch = uploadImport($manager, importFile([
        'Patients' => [patientHeaders(), ['P1', 'Diallo', 'Awa', 'F', '0700000001', 'Abidjan']],
        'Traitements' => [
            treatmentHeaders(),
            ['T1', 'P1', $code, '01/02/2026', '101', null, null, null],
            ['T2', 'P1', $code, '01/03/2026', '102', null, null, null],
            ['T3', '0042', $code, '01/03/2026', '101', null, null, null],
            ['T4', '0042', $code, '01/01/2026', '102', null, 'Clôturé', 'Injoignable'],
        ],
    ]));

    $errors = $batch->rows()->where('sheet', 'treatments')->get()->mapWithKeys(fn (ImportRow $row) => [
        $row->reference => collect($row->errors)->pluck('key')->all(),
    ]);

    expect($errors['T1'])->toContain('imports.errors.several_ongoing');
    expect($errors['T2'])->toContain('imports.errors.several_ongoing');
    expect($errors['T3'])->toContain('imports.errors.already_ongoing');
    expect($errors['T4'])->toBe([]);
});

test('treatments close themselves when every followed disease is resolved, or with the reason given', function () {
    $setup = importSetup();
    $manager = actingAsManagerOf($setup['center']);
    $code = $setup['practitioner']->full_code;

    $batch = uploadImport($manager, importFile([
        'Patients' => [patientHeaders(), ['P1', 'Diallo', 'Awa', 'F', '0700000001', 'Abidjan']],
        'Traitements' => [
            treatmentHeaders(),
            ['T1', 'P1', $code, '01/01/2026', '101', null, null, null],
            ['T2', 'P1', $code, '01/02/2026', '102', null, 'Clôturé', 'Protocole non suivi'],
        ],
        'Séances' => [
            sessionHeaders(),
            ['T1', '10/01/2026', null, null, null, '101=En cours'],
            ['T1', '20/01/2026', null, null, null, '101=Guéri'],
        ],
    ]));

    expect(errorKeys($batch))->toBe([]);
    $this->actingAs($manager)->post(route('admin.imports.commit', $batch))->assertSessionHas('success');

    $treatments = Treatment::query()->where('import_batch_id', $batch->id)->orderBy('started_at')->get();
    expect($treatments[0]->currentStatusName())->toBe('closed');
    expect($treatments[0]->closure_reason)->toBe('resolved');
    expect($treatments[1]->currentStatusName())->toBe('closed');
    expect($treatments[1]->closure_reason)->toBe('protocol_not_followed');
});

test('a probable duplicate must be settled: link attaches the treatments to the existing patient', function () {
    $setup = importSetup();
    $manager = actingAsManagerOf($setup['center']);
    $existing = Patient::factory()->create([
        'intake_center_id' => $setup['center']->id,
        'last_name' => 'Diallo',
        'first_name' => 'Awa',
        'phone' => '07 00 00 00 01',
    ]);

    $batch = uploadImport($manager, importFile([
        'Patients' => [patientHeaders(), ['P1', 'DIALLO', 'Awa', 'F', '+225 0700000001', 'Abidjan']],
        'Traitements' => [treatmentHeaders(), ['T1', 'P1', $setup['practitioner']->full_code, '01/02/2026', '101', null, null, null]],
    ]));

    $row = $batch->rows()->where('sheet', 'patients')->firstOrFail();
    expect($row->duplicate_patient_id)->toBe($existing->id);
    expect($batch->summary['pending_decisions'])->toBe(1);

    $this->actingAs($manager)->post(route('admin.imports.commit', $batch))->assertSessionHas('error');

    $this->actingAs($manager)->put(route('admin.imports.decide', $batch), ['decisions' => [$row->id => 'link']])->assertRedirect();
    $this->actingAs($manager)->post(route('admin.imports.commit', $batch))->assertSessionHas('success');

    expect(Patient::query()->count())->toBe(1);
    expect($existing->treatments()->count())->toBe(1);
});

test('relatives sharing a phone and a family name are not taken for duplicates', function () {
    $setup = importSetup();
    $manager = actingAsManagerOf($setup['center']);
    Patient::factory()->create(['intake_center_id' => $setup['center']->id, 'last_name' => 'Keita', 'first_name' => 'Amina', 'phone' => '0700000001']);

    $batch = uploadImport($manager, importFile([
        'Patients' => [patientHeaders(), ['P1', 'KEITA', 'Ibrahim', 'H', '0700000001', 'Abidjan']],
    ]));

    expect($batch->rows()->firstOrFail()->duplicate_patient_id)->toBeNull();
    expect($batch->summary['pending_decisions'])->toBe(0);
});

test('skipping a duplicate skips its treatments too', function () {
    $setup = importSetup();
    $manager = actingAsManagerOf($setup['center']);
    Patient::factory()->create(['intake_center_id' => $setup['center']->id, 'last_name' => 'Diallo', 'first_name' => 'Awa', 'phone' => '0700000001']);

    $batch = uploadImport($manager, importFile([
        'Patients' => [patientHeaders(), ['P1', 'Diallo', 'Awa', 'F', '0700000001', 'Abidjan']],
        'Traitements' => [treatmentHeaders(), ['T1', 'P1', $setup['practitioner']->full_code, '01/02/2026', '101', null, null, null]],
    ]));

    $row = $batch->rows()->where('sheet', 'patients')->firstOrFail();
    $this->actingAs($manager)->put(route('admin.imports.decide', $batch), ['decisions' => [$row->id => 'skip']]);

    expect($batch->refresh()->summary['skipped'])->toMatchArray(['patients' => 1, 'treatments' => 1]);
    $this->actingAs($manager)->post(route('admin.imports.commit', $batch))->assertSessionHas('success');
    expect(Treatment::query()->count())->toBe(0);
});

test('without the direct right, a practitioner sends the import to the manager, who approves it', function () {
    Notification::fake();
    $setup = importSetup();
    $manager = actingAsManagerOf($setup['center']);
    $practitioner = actingAsPractitionerOf($setup['center']);

    $batch = uploadImport($practitioner, importFile([
        'Patients' => [patientHeaders(), ['P1', 'Diallo', 'Awa', 'F', '0700000001', 'Abidjan']],
    ]));

    $this->actingAs($practitioner)->post(route('admin.imports.commit', $batch))->assertForbidden();

    $this->actingAs($practitioner)->post(route('admin.imports.submit', $batch))->assertSessionHas('success');
    expect($batch->refresh()->status)->toBe(ImportBatch::STATUS_PENDING);
    Notification::assertSentTo($manager, ImportSubmittedNotification::class);

    $this->actingAs($practitioner)->post(route('admin.imports.approve', $batch))->assertForbidden();
    $this->actingAs($manager)->post(route('admin.imports.approve', $batch))->assertSessionHas('success');

    expect($batch->refresh()->status)->toBe(ImportBatch::STATUS_IMPORTED);
    expect($batch->reviewed_by)->toBe($manager->id);
    expect(Patient::query()->where('import_batch_id', $batch->id)->count())->toBe(1);
    Notification::assertSentTo($practitioner, ImportReviewedNotification::class);
});

test('the manager still gets the in-app notification when the mail server is down', function () {
    config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]);
    $setup = importSetup();
    $manager = actingAsManagerOf($setup['center']);
    $practitioner = actingAsPractitionerOf($setup['center']);

    $batch = uploadImport($practitioner, importFile([
        'Patients' => [patientHeaders(), ['P1', 'Diallo', 'Awa', 'F', '0700000001', 'Abidjan']],
    ]));

    $this->actingAs($practitioner)->post(route('admin.imports.submit', $batch))->assertSessionHas('success');

    expect($batch->refresh()->status)->toBe(ImportBatch::STATUS_PENDING);
    expect($manager->notifications()->where('data->type', 'import_submitted')->count())->toBe(1);
});

test('the manager can reject a pending import', function () {
    Notification::fake();
    $setup = importSetup();
    $manager = actingAsManagerOf($setup['center']);
    $practitioner = actingAsPractitionerOf($setup['center']);

    $batch = uploadImport($practitioner, importFile([
        'Patients' => [patientHeaders(), ['P1', 'Diallo', 'Awa', 'F', '0700000001', 'Abidjan']],
    ]));
    $this->actingAs($practitioner)->post(route('admin.imports.submit', $batch));

    $this->actingAs($manager)->post(route('admin.imports.reject', $batch), ['reason' => 'Doublons'])->assertSessionHas('success');

    expect($batch->refresh()->status)->toBe(ImportBatch::STATUS_REJECTED);
    expect($batch->rejection_reason)->toBe('Doublons');
    expect(Patient::query()->count())->toBe(0);
    Notification::assertSentTo($practitioner, ImportReviewedNotification::class);
});

test('a manager can grant the direct import right to a practitioner of their center', function () {
    $setup = importSetup();
    $manager = actingAsManagerOf($setup['center']);
    $practitioner = actingAsPractitionerOf($setup['center']);

    $this->actingAs($manager)
        ->put(route('admin.users.center-modules.update', $practitioner), ['modules' => null, 'import_direct' => true])
        ->assertRedirect();

    $batch = uploadImport($practitioner, importFile([
        'Patients' => [patientHeaders(), ['P1', 'Diallo', 'Awa', 'F', '0700000001', 'Abidjan']],
    ]));

    $this->actingAs($practitioner)->post(route('admin.imports.commit', $batch))->assertSessionHas('success');
    expect($batch->refresh()->status)->toBe(ImportBatch::STATUS_IMPORTED);
});

test('the direct right is limited to the center it was granted on', function () {
    $setup = importSetup();
    $otherCenter = Center::factory()->create();
    $manager = actingAsManagerOf($setup['center']);
    $practitioner = actingAsPractitionerOf($setup['center'], $otherCenter);

    $this->actingAs($manager)
        ->put(route('admin.users.center-modules.update', $practitioner), ['modules' => null, 'import_direct' => true]);

    $batch = uploadImport($practitioner->fresh(), importFile([
        'Patients' => [patientHeaders(), ['P1', 'Diallo', 'Awa', 'F', '0700000001', 'Abidjan']],
    ]));
    // Same account, now working on the other center.
    $other = ImportBatch::query()->create([
        'center_id' => $otherCenter->id, 'created_by' => $practitioner->id, 'status' => 'analyzed', 'original_name' => 'x.xlsx',
        'summary' => ['errors' => 0, 'pending_decisions' => 0, 'rows' => ['patients' => 1]],
    ]);

    $this->actingAs($practitioner)->withSession(['active_center_id' => $otherCenter->id])
        ->post(route('admin.imports.commit', $other))->assertForbidden();
    expect($batch->status)->toBe(ImportBatch::STATUS_ANALYZED);
});

test('imports of another center are not visible', function () {
    $setup = importSetup();
    $manager = actingAsManagerOf($setup['center']);
    $otherManager = actingAsManagerOf(Center::factory()->create());

    $batch = uploadImport($manager, importFile([
        'Patients' => [patientHeaders(), ['P1', 'Diallo', 'Awa', 'F', '0700000001', 'Abidjan']],
    ]));

    $this->actingAs($otherManager)->get(route('admin.imports.show', $batch))->assertForbidden();
    $this->actingAs($otherManager)->post(route('admin.imports.commit', $batch))->assertForbidden();
});

test('an import can be undone until its data is touched', function () {
    $setup = importSetup();
    $manager = actingAsManagerOf($setup['center']);
    $file = fn () => importFile([
        'Patients' => [patientHeaders(), ['P1', 'Diallo', 'Awa', 'F', '0700000001', 'Abidjan']],
        'Traitements' => [treatmentHeaders(), ['T1', 'P1', $setup['practitioner']->full_code, '01/02/2026', '101', null, null, null]],
        'Séances' => [sessionHeaders(), ['T1', '05/02/2026', null, null, null, '101=En cours']],
    ]);

    $batch = uploadImport($manager, $file());
    $this->actingAs($manager)->post(route('admin.imports.commit', $batch));
    $this->actingAs($manager)->post(route('admin.imports.undo', $batch))->assertSessionHas('success');

    expect($batch->refresh()->status)->toBe(ImportBatch::STATUS_UNDONE);
    expect(Patient::query()->count())->toBe(0);
    expect(Treatment::query()->count())->toBe(0);

    $second = uploadImport($manager, $file());
    $this->actingAs($manager)->post(route('admin.imports.commit', $second));
    $treatment = Treatment::query()->where('import_batch_id', $second->id)->firstOrFail();
    $treatment->sessions()->create(['session_date' => '2026-02-10', 'modality' => 'in_person', 'created_by' => $manager->id]);

    $this->actingAs($manager)->post(route('admin.imports.undo', $second))->assertSessionHas('error');
    expect(Patient::query()->count())->toBe(1);
});

test('the annotated copy marks each problem on its cell', function () {
    $setup = importSetup();
    $manager = actingAsManagerOf($setup['center']);

    $batch = uploadImport($manager, importFile([
        'Patients' => [patientHeaders(), ['P1', 'Diallo', 'Awa', 'Z', '0700000001', 'Abidjan']],
    ]));

    $response = $this->actingAs($manager)->get(route('admin.imports.annotated', $batch));

    $response->assertOk();
    $sheet = IOFactory::load($response->baseResponse->getFile()->getPathname())->getSheetByName('Patients');
    expect($sheet->getComment('D2')->getText()->getPlainText())->toContain('Valeur non reconnue');
});

test('the import pages render', function () {
    $setup = importSetup();
    $manager = actingAsManagerOf($setup['center']);
    $batch = uploadImport($manager, importFile([
        'Patients' => [patientHeaders(), ['P1', 'Diallo', 'Awa', 'Z', '0700000001', 'Abidjan']],
    ]));

    $this->actingAs($manager)->get(route('admin.imports.index'))
        ->assertInertia(fn ($page) => $page->component('Admin/Imports/Index')->has('batches.data', 1));

    $this->actingAs($manager)->get(route('admin.imports.show', $batch))
        ->assertInertia(fn ($page) => $page->component('Admin/Imports/Show')
            ->where('can.direct', true)
            ->where('rows.0.errors.0.column', 'Genre'));
});
