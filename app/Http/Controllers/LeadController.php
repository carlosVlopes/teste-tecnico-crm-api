<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreLeadRequest;
use App\Http\Resources\LeadResource;
use App\Models\Lead;
use App\Services\CrmApiClient;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class LeadController extends Controller
{
    private const DEFAULT_PER_PAGE = 50;

    private const MAX_PER_PAGE = 100;

    public function index(Request $request)
    {
        $query = Lead::query();

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('source')) {
            $query->where('source', $request->source);
        }

        if ($request->filled('search')) {
            $search = '%' . $request->search . '%';

            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', $search)
                    ->orWhere('email', 'like', $search)
                    ->orWhere('company', 'like', $search);
            });
        }

        $leads = $query->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->paginate($this->perPage($request));

        $summary = [];
        foreach (Lead::STATUSES as $status) {
            $summary[$status] = Lead::where('status', $status)->count();
        }

        return response()->json([
            'data' => $leads->items(),
            'meta' => [
                'current_page' => $leads->currentPage(),
                'per_page' => $leads->perPage(),
                'total' => $leads->total(),
                'last_page' => $leads->lastPage(),
            ],
            'total' => $leads->total(),
            'summary' => $summary,
        ]);
    }

    /**
     * Mesmo comportamento do /leads do CRM central: padrão 50, máximo 100,
     * valor inválido ou zero volta para o padrão e negativo vira 1.
     */
    private function perPage(Request $request): int
    {
        $perPage = $request->query('per_page');

        if (!is_numeric($perPage) || (int) $perPage === 0) {
            return self::DEFAULT_PER_PAGE;
        }

        return max(1, min(self::MAX_PER_PAGE, (int) $perPage));
    }

    public function show($id)
    {
        $lead = Lead::find($id);

        if (!$lead) {
            return response()->json(['message' => 'Lead não encontrado'], 404);
        }

        return new LeadResource($lead);
    }

    public function store(StoreLeadRequest $request)
    {
        $data = $request->validated();

        $data['status'] = $data['status'] ?? 'NEW';

        $lead = Lead::create($data);

        return response()->json($lead, 201);
    }

    public function update(Request $request, $id)
    {
        $lead = Lead::find($id);

        if (!$lead) {
            return response()->json(['error' => 'Lead not found'], 404);
        }

        $statuses = $request->has('status') ? (new CrmApiClient())->getStatuses() : [];

        $data = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'email' => ['sometimes', 'required', 'email', Rule::unique('leads', 'email')->ignore($lead->id)],
            'phone' => 'nullable|string',
            'company' => 'nullable|string',
            'source' => 'sometimes|string',
            'status' => ['sometimes', Rule::in($statuses)],
            'notes' => 'nullable|string',
        ]);

        // Lido antes do fill(): depois dele, isClosed() olharia o status novo
        $wasClosed = $lead->isClosed();

        $lead->fill($data);

        // Leads ganhos ou perdidos só aceitam alteração em notes.
        // getDirty() compara com o banco, então reenviar valores iguais não bloqueia.
        $blockedChanges = array_diff(array_keys($lead->getDirty()), ['notes']);

        if ($wasClosed && $blockedChanges) {
            return response()->json([
                'message' => 'Lead finalizado: apenas o campo notes pode ser alterado',
                'fields' => array_values($blockedChanges),
            ], 400);
        }

        $lead->save();

        return response()->json($lead);
    }

    public function destroy($id)
    {
        $lead = Lead::findOrFail($id);
        $lead->delete();

        return response()->json(['message' => 'Lead removido com sucesso']);
    }
}
