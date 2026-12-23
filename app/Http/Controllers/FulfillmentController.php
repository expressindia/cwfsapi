<?php

namespace App\Http\Controllers;

use App\Models\FulfillmentOrder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;

class FulfillmentController extends Controller
{
    public function index(Request $request)
    {
        $filters = Validator::make($request->query(), [
            'search' => ['nullable', 'string'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        abort_if($filters->fails(), 400, 'Invalid search.');

        $search = trim($request->query('search') ?? '');
        $from = $request->query('from');
        $to = $request->query('to');

        // Dates entered the wrong way round still mean the same range.
        if ($from && $to && $from > $to) {
            [$from, $to] = [$to, $from];
        }

        $fulfillments = FulfillmentOrder::query()
            ->when($search !== '', fn ($query) => $query->search($search))
            ->when($from, fn ($query) => $query->where('created_at', '>=', Carbon::parse($from)))
            ->when($to, fn ($query) => $query->where('created_at', '<', Carbon::parse($to)->addDay()))
            ->latest()
            ->paginate(25);

        $filtered = $search !== '' || $from || $to;

        return view('fulfillments.index', compact('fulfillments', 'search', 'from', 'to', 'filtered'));
    }
    public function show(FulfillmentOrder $fulfillment)
    {
        $fulfillment->load(['shipments' => fn ($query) => $query->orderBy('id')]);

        return view('fulfillments.show', compact('fulfillment'));
    }
}