<?php

namespace App\Http\Controllers;

use App\Models\FulfillmentOrder;
use Illuminate\Http\Request;

class FulfillmentController extends Controller
{
    public function index(Request $request)
    {
        $search = trim($request->query->getString('search'));

        $fulfillments = FulfillmentOrder::query()
            ->when($search !== '', fn ($query) => $query->search($search))
            ->latest()
            ->paginate(25);

        return view('fulfillments.index', compact('fulfillments', 'search'));
    }
    public function show(FulfillmentOrder $fulfillment)
    {
        $fulfillment->load(['shipments' => fn ($query) => $query->orderBy('id')]);

        return view('fulfillments.show', compact('fulfillment'));
    }
}