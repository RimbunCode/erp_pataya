<?php

namespace App\Http\Controllers\Helpdesk;

use App\Http\Controllers\Controller;
use App\Http\Requests\Helpdesk\TicketRequest;
use App\Http\Requests\Helpdesk\TicketResponseRequest;
use App\Models\Helpdesk\Ticket;
use App\Services\Core\BufferedAttachmentService;
use App\Services\Core\PermissionChecker;
use App\Services\Core\Setting\OtherModuleDefaultsResolver;
use App\Services\Helpdesk\TicketService;
use App\Traits\GuardsRecordChanges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class TicketController extends Controller {
    use GuardsRecordChanges;

    public function __construct(Request $request, TicketService $service) {
        $this->service = $service;
        parent::__construct($request, Ticket::class);
    }

    protected function enforcePermission(string $method): ?string {
        return match ($method) {
            'markDone', 'updateTicket' => 'write',
            default                    => null,
        };
    }

    /** Hanya pembuat, penerima tugas (langsung atau lewat peran), dan pemegang izin `write` atas tiket. */
    protected function authorizeRecordChange(Model $record): void {
        \assert($record instanceof Ticket);
        abort_unless($record->canBeChangedBy(request()->user(), PermissionChecker::forUser(request())), 403);
    }

    public function index(Request $request) {
        if ($request->code) {
            $ticket = Ticket::where('code', $request->code)->firstOrFail();

            return redirect()->route('tickets.show', $ticket);
        }

        $this->setBreadcrumbs();
        Ticket::dataTable($request);

        return Inertia::render('Helpdesk/Tickets/Index');
    }

    public function create() {
        $this->setBreadcrumbs();

        return Inertia::render('Helpdesk/Tickets/Show', [
            'defaults' => app(OtherModuleDefaultsResolver::class)->forTicket(),
        ]);
    }

    public function store(TicketRequest $request) {
        $data              = $request->validated();
        $data['branch_id'] = $request->session()->get('currentBranch');
        DB::beginTransaction();
        $ticket = $this->service->create($data);
        DB::commit();

        return redirect()->route('tickets.show', $ticket)->with('id', $ticket->id);
    }

    public function show(Ticket $ticket) {
        $this->setBreadcrumbs($ticket);
        $ticket->showDetail();

        return Inertia::render('Helpdesk/Tickets/Show', [
            'ticket' => function () use ($ticket) {
                $ticket->loadRelations();

                return $ticket;
            },
            'canChange' => $ticket->canBeChangedBy(request()->user(), PermissionChecker::forUser(request())),
        ]);
    }

    protected function beforeDestroy(Model $data): void {
        $this->authorizeRecordChange($data);
    }

    public function update(TicketRequest $request, Ticket $ticket) {
        $this->authorizeRecordChange($ticket);
        DB::beginTransaction();
        $this->service->update($ticket, $request->validated());
        DB::commit();

        return back();
    }

    public function markDone(Ticket $ticket) {
        $this->authorizeRecordChange($ticket);
        DB::beginTransaction();
        $this->service->markDone($ticket);
        DB::commit();

        return redirect()->route('tickets.show', $ticket);
    }

    public function updateTicket(TicketResponseRequest $request, Ticket $ticket) {
        $this->authorizeRecordChange($ticket);
        DB::beginTransaction();
        $this->service->updateTicket($ticket, $request->validated());
        BufferedAttachmentService::attach($ticket, $request);
        DB::commit();

        return redirect()->route('tickets.show', $ticket);
    }
}
