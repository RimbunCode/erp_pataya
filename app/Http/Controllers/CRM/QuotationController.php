<?php

namespace App\Http\Controllers\CRM;

use App\Enums\DefaultsDocumentType;
use App\Http\Controllers\Controller;
use App\Http\Requests\CRM\QuotationRequest;
use App\Http\Requests\CRM\QuotationSectionTemplateRequest;
use App\Models\Core\CoreSetting;
use App\Models\Core\PrintTemplate;
use App\Models\CRM\Opportunity;
use App\Models\CRM\Quotation;
use App\Models\CRM\QuotationSectionTemplate;
use App\Services\Core\Setting\DocumentDefaultsResolver;
use App\Services\Core\Setting\OtherModuleDefaultsResolver;
use App\Services\Core\Setting\SettingsService;
use App\Services\CRM\QuotationService;
use App\Services\Finances\Tax\DocumentTaxRules;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class QuotationController extends Controller {
    public function __construct(Request $request, QuotationService $service) {
        $this->service = $service;
        parent::__construct($request, Quotation::class);
    }

    protected function enforcePermission(string $method) {
        if ($method === 'storeSectionTemplate') {
            return ['create', 'write'];
        }
    }

    public function index(Request $request) {
        $this->setBreadcrumbs();
        Quotation::dataTable($request);

        return Inertia::render('CRM/Quotations/Index', [
            'defaults' => app(DocumentDefaultsResolver::class)->defaultsFor(DefaultsDocumentType::Quotation),
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(Request $request, ?string $ref = null) {
        // Nilai awal dari pengaturan Core: kota terbit surat (dapat diubah per dokumen).
        $preferenceDefaults = [
            'issued_city' => app(SettingsService::class)->get(CoreSetting::class)->city,
        ];

        if ($ref) {
            $split    = \explode('/', $ref);
            $modelOri = $split[0] ?? null;
            if ($modelOri) {
                switch ($modelOri) {
                    case 'opportunity':
                        $opportunity = Opportunity::find($split[1]);
                        if ($opportunity) {
                            $existingDraft = Quotation::where('referenceable_type', Opportunity::class)
                                ->where('referenceable_id', $opportunity->id)
                                ->whereRaw('json_overlaps(`status`, ?)', [json_encode(['draft'])])
                                ->where('created_by_id', $request->user()->id)
                                ->first();
                            if ($existingDraft) {
                                return redirect()->route('quotations.show', $existingDraft);
                            }
                            $defaultData = [
                                ...$preferenceDefaults,
                                'date'               => now(),
                                'customer'           => $opportunity->customer,
                                'opportunity'        => $opportunity,
                                'referenceable_type' => Opportunity::class,
                                'referenceable_id'   => $opportunity->id,
                                'referenceable'      => $opportunity,
                            ];
                        }
                        break;
                }
            }
        }

        $this->setBreadcrumbs('crm.quotation.new');

        return Inertia::render('CRM/Quotations/Show', [
            'taxRuleVersions' => fn () => app(DocumentTaxRules::class)->versionsForClient(),
            'defaultData'     => $defaultData ?? $preferenceDefaults,
            'defaults'        => [
                ...app(DocumentDefaultsResolver::class)->defaultsFor(DefaultsDocumentType::Quotation),
                'quotation_validity_days' => app(OtherModuleDefaultsResolver::class)->quotationValidityDays(),
            ],
            'sectionTemplates' => $this->sectionTemplates(),
        ]);
    }

    /**
     * Template blok teks untuk tombol "Ambil dari template" dan usulan otomatis
     * saat jenis Quotation dipilih. Tabelnya kecil, jadi dikirim utuh sebagai prop.
     *
     * @return Collection<int, QuotationSectionTemplate>
     */
    private function sectionTemplates(): Collection {
        return QuotationSectionTemplate::orderBy('order')
            ->get(['id', 'name', 'quotation_type', 'title', 'content', 'content_json', 'order']);
    }

    /**
     * Simpan blok teks yang sudah diedit di form Quotation sebagai template baru.
     */
    public function storeSectionTemplate(QuotationSectionTemplateRequest $request) {
        $data = $request->validated();

        $nextOrder = ((int) QuotationSectionTemplate::max('order')) + 1;
        QuotationSectionTemplate::create([
            'name'           => $data['name'],
            'title'          => $data['title'],
            'quotation_type' => $data['quotation_type'] ?? null,
            'content'        => $data['content'],
            'content_json'   => $data['content_json'] ?? null,
            'order'          => $nextOrder,
        ]);

        return back();
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(QuotationRequest $request) {
        $data = $request->validated();
        // Sumber header hanya Opportunity yang masih ada.
        if (filled($data['referenceable_type'] ?? null) && ($data['referenceable_type'] !== Opportunity::class
            || ! Opportunity::query()->whereKey($data['referenceable_id'] ?? null)->exists())) {
            throw ValidationException::withMessages(['referenceable_id' => __('core/errors.source_not_available')]);
        }
        DB::beginTransaction();
        $data['branch_id']     = $request->session()->get('currentBranch');
        $data['created_by_id'] = $request->user()->id;
        $quotation             = $this->service->create($data);
        DB::commit();

        return redirect()->route('quotations.show', $quotation)->with('id', $quotation->id);
    }

    public function show(Quotation $quotation) {
        $this->setBreadcrumbs($quotation);
        $quotation->showDetail();

        return Inertia::render('CRM/Quotations/Show', [
            'taxRuleVersions' => fn () => app(DocumentTaxRules::class)->versionsForClient(),
            'quotation'       => function () use ($quotation) {
                $quotation->loadRelations();

                return $quotation;
            },
            'sectionTemplates' => $this->sectionTemplates(),
            // Hanya peringatan pada dialog pengajuan (keputusan 13, 26 Desember 2026); submit tidak ditolak.
            'isExpired' => fn () => $quotation->isExpired(),
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(QuotationRequest $request, Quotation $quotation) {
        $data = $request->validated();
        // Sumber dokumen tidak bisa diganti lewat ubah.
        unset($data['referenceable_type'], $data['referenceable_id']);
        DB::beginTransaction();
        $this->service->update($quotation, $data);
        DB::commit();

        return redirect()->back();
    }

    /**
     * Cetak Quotation dengan template sesuai jenisnya (AC8.2). Template yang dipilih
     * eksplisit lewat URL tetap dihormati. Bila template jenis itu belum ada,
     * Controller::print() jatuh ke template `is_default` supaya pencetakan tidak gagal.
     */
    public function print(Request $request, mixed $id, ?PrintTemplate $printTemplate = null) {
        if (! $printTemplate) {
            $type         = Quotation::find($id)?->type;
            $templateName = Quotation::PRINT_TEMPLATE_BY_TYPE[$type] ?? null;

            if ($templateName) {
                $printTemplate = PrintTemplate::where('model', Quotation::class)
                    ->where('name', $templateName)
                    ->first();
            }
        }

        return parent::print($request, $id, $printTemplate);
    }

    /**
     * Submit Quotation.
     */
    public function submit(Request $request, Quotation $quotation) {
        $this->service->submit($quotation);

        return redirect()->back();
    }
}
