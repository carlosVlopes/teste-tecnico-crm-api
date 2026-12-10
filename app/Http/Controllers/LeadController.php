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
    public function index(Request $request)
    {
        $query = Lead::query();

        if ($request->has('status')) {
            $query->where('status', $request->status);
        }

        if ($request->has('source')) {
            $query->where('source', $request->source);
        }

        if ($request->has('search')) {
            $query->where('name', 'like', '%' . $request->search . '%')
                ->orWhere('email', 'like', '%' . $request->search . '%')
                ->orWhere('company', 'like', '%' . $request->search . '%');
        }

        $leads = $query->orderBy('created_at', 'desc')->get();

        $summary = [];
        foreach (Lead::STATUSES as $status) {
            $summary[$status] = Lead::where('status', $status)->count();
        }

        return response()->json([
            'data' => $leads,
            'total' => $leads->count(),
            'summary' => $summary,
        ]);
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
