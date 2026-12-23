@extends('layouts.app')

@section('title', 'Fulfillments - CWFSAPI')

@section('page-title', 'Fulfillments')

@section('content')

<div class="container-fluid px-0">

    {{-- =========================================================
         Page Header
    ========================================================== --}}

    <div class="d-flex justify-content-between align-items-center mb-4">

        <div>

            <h3 class="fw-semibold mb-1">
                Fulfillments
            </h3>

            <p class="text-muted mb-0">
                View and manage Fullscript fulfillment orders.
            </p>

        </div>

        <div>

            <span class="badge bg-primary px-3 py-2">

                <i class="bi bi-box-seam me-1"></i>

                Fulfillments

            </span>

        </div>

    </div>


    {{-- =========================================================
         Fulfillment Card
    ========================================================== --}}

    <div class="card dashboard-card">

        <div class="card-body p-4">


            {{-- Card Header --}}
            <div class="d-flex justify-content-between align-items-center mb-4">

                <div class="d-flex align-items-center">

                    <div class="status-icon success me-3">

                        <i class="bi bi-box-seam"></i>

                    </div>

                    <div>

                        <h5 class="mb-1">
                            Fulfillment Orders
                        </h5>

                        <small class="text-muted">
                            Shopify and Fullscript fulfillment information
                        </small>

                    </div>

                </div>


                @if($fulfillments->count())

                    <span class="badge bg-success px-3 py-2">

                        <i class="bi bi-check-circle me-1"></i>

                        {{ $fulfillments->total() }} {{ Str::plural('Order', $fulfillments->total()) }}

                    </span>

                @endif

            </div>


            {{-- Search --}}
            <form method="GET" action="{{ route('fulfillments.index') }}" class="row g-2 align-items-end mb-4">
                <div class="col-12 col-xl-5">
                    <label for="fulfillment-search" class="form-label">Search Fulfillments</label>
                    <input
                        type="text"
                        id="fulfillment-search"
                        name="search"
                        class="form-control"
                        value="{{ $search }}"
                        placeholder="Order number, Fullscript order ID or tracking number"
                        autocomplete="off"
                    >
                </div>
                <div class="col-auto">
                    <label for="fulfillment-from" class="form-label">Created From</label>
                    <input type="date" id="fulfillment-from" name="from" class="form-control" value="{{ $from }}">
                </div>
                <div class="col-auto">
                    <label for="fulfillment-to" class="form-label">Created To</label>
                    <input type="date" id="fulfillment-to" name="to" class="form-control" value="{{ $to }}">
                </div>
                <div class="col-auto">
                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-search me-1"></i> Search
                    </button>
                </div>
                @if($filtered)
                    <div class="col-auto">
                        <a href="{{ route('fulfillments.index') }}" class="btn btn-outline-secondary">
                            <i class="bi bi-x-circle me-1"></i> Clear Search
                        </a>
                    </div>
                @endif
            </form>


            {{-- =================================================
                 Fulfillment Table
            ================================================== --}}

            @if($fulfillments->count())

                <div class="table-responsive">

                    <table class="table table-hover align-middle mb-0">

                        <thead>

                            <tr>

                                <th>
                                    ID
                                </th>

                                <th>
                                    Shopify Order Name
                                </th>

                                <th>
                                    Shopify Order
                                </th>

                                <th>
                                    Fullscript Order
                                </th>

                                <th>
                                    Status
                                </th>

                                <th>
                                    Created
                                </th>

                                <th class="text-center">
                                    Action
                                </th>

                            </tr>

                        </thead>


                        <tbody>

                        @foreach($fulfillments as $fulfillment)

                            <tr>

                                {{-- ID --}}
                                <td>

                                    <strong>
                                        #{{ $fulfillment->id }}
                                    </strong>

                                </td>


                                {{-- Shopify Order Name --}}
                                <td>

                                    @if(!empty($fulfillment->shopify_order_name))

                                        <strong>
                                            {{ $fulfillment->shopify_order_name }}
                                        </strong>

                                    @else

                                        <span class="text-muted">
                                            -
                                        </span>

                                    @endif

                                </td>


                                {{-- Shopify Order --}}
                                <td>

                                    @if(!empty($fulfillment->shopify_order_id))

                                        <code class="text-break">
                                            {{ $fulfillment->shopify_order_id }}
                                        </code>

                                    @else

                                        <span class="text-muted">
                                            -
                                        </span>

                                    @endif

                                </td>


                                {{-- Fullscript Order --}}
                                <td>

                                    @if(!empty($fulfillment->fullscript_order_id))

                                        <strong>
                                            {{ $fulfillment->fullscript_order_id }}
                                        </strong>

                                    @else

                                        <span class="text-muted">
                                            -
                                        </span>

                                    @endif

                                </td>


                                {{-- Status --}}
                                <td>

                                    @php
                                        $status = strtolower(
                                            $fulfillment->status ?? ''
                                        );
                                    @endphp


                                    @if($status === 'shipped')

                                        <span class="badge bg-success">

                                            <i class="bi bi-check-circle me-1"></i>

                                            Shipped

                                        </span>


                                    @elseif($status === 'processing')

                                        <span class="badge bg-warning text-dark">

                                            <i class="bi bi-hourglass-split me-1"></i>

                                            Processing

                                        </span>


                                    @elseif($status === 'cancelled')

                                        <span class="badge bg-danger">

                                            <i class="bi bi-x-circle me-1"></i>

                                            Cancelled

                                        </span>


                                    @elseif($status === 'failed')

                                        <span class="badge bg-danger">

                                            <i class="bi bi-exclamation-circle me-1"></i>

                                            Failed

                                        </span>


                                    @elseif($fulfillment->submissionProblem())

                                        <span class="badge bg-danger">

                                            <i class="bi bi-exclamation-circle me-1"></i>

                                            {{ $status === 'submission_review' ? 'Submission needs review' : 'Submission failed' }}

                                        </span>


                                    @else

                                        <span class="badge bg-secondary">

                                            {{ $fulfillment->status ?? 'Unknown' }}

                                        </span>

                                    @endif

                                </td>


                                {{-- Created --}}
                                <td>

                                    @if($fulfillment->created_at)

                                        <div>
                                            {{ $fulfillment->created_at->format('Y-m-d') }}
                                        </div>

                                        <small class="text-muted">

                                            {{ $fulfillment->created_at->format('H:i:s') }}

                                        </small>

                                    @else

                                        <span class="text-muted">
                                            -
                                        </span>

                                    @endif

                                </td>


                                {{-- View --}}
                                <td class="text-center">

                                    <a
                                        href="{{ route('fulfillments.show', $fulfillment) }}"
                                        class="btn btn-sm btn-outline-primary"
                                    >

                                        <i class="bi bi-eye me-1"></i>

                                        View

                                    </a>

                                </td>

                            </tr>

                        @endforeach

                        </tbody>

                    </table>

                </div>


                {{-- =================================================
                     Pagination
                ================================================== --}}

                
                @if($fulfillments->hasPages())
                    <div class="card-footer bg-white border-top py-3">
                        <div class="products-pagination">
                            {{ $fulfillments->withQueryString()->links('pagination::bootstrap-5') }}
                        </div>
                    </div>
                @endif



            @else

                {{-- =================================================
                     Empty State
                ================================================== --}}

                <div class="text-center py-5">

                    <div class="status-icon success mx-auto mb-3">

                        <i class="bi bi-box-seam"></i>

                    </div>


                    <h5 class="mb-2">
                        {{ $filtered ? 'No Matching Orders' : 'No Fulfillment Orders' }}
                    </h5>


                    <p class="text-muted mb-0">
                        @if($filtered)
                            No fulfillment orders match your search.
                        @else
                            No fulfillment orders have been created yet.
                        @endif
                    </p>

                </div>

            @endif

        </div>

    </div>

</div>

@endsection