@extends('layouts.app')

@section('content')

<div class="container-fluid">

    {{-- Page Header --}}
    <div class="d-flex justify-content-between align-items-center mb-4">

        <div>
            <h1 class="h3 mb-1">
                Orders
            </h1>

            <p class="text-muted mb-0">
                Orders assigned to FSWarehouse
            </p>
        </div>

    </div>


    {{-- Error --}}
    @if(!empty($error))

        <div class="alert alert-danger">

            <i class="bi bi-exclamation-triangle"></i>

            <strong>Error:</strong>

            {{ $error }}

        </div>

    @endif


    {{-- Orders --}}
    <div class="card">

        <div class="card-header d-flex justify-content-between align-items-center">

            <h5 class="mb-0">
                FSWarehouse Orders
            </h5>

            <span class="badge bg-primary">
                {{ count($orders ?? []) }} Orders
            </span>

        </div>


        <div class="card-body p-0">

            {{-- Search by Shopify order ID --}}
            <div class="p-3 border-bottom">
                <form method="GET" action="{{ route('orders.index') }}" class="row g-2 align-items-end">
                    <div class="col-md-6 col-lg-4">
                        <label for="order-search" class="form-label">Search by Shopify Order Number</label>
                        <input
                            type="text"
                            id="order-search"
                            name="search"
                            class="form-control"
                            value="{{ $search ?? request('search') }}"
                            placeholder="Enter order number, e.g. #1037"
                            inputmode="numeric"
                            autocomplete="off"
                        >
                        <div class="form-text">Enter the customer-facing order number, for example #1037 or 1037.</div>
                    </div>
                    <div class="col-auto">
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-search me-1"></i> Search
                        </button>
                    </div>
                    @if(!empty($search))
                        <div class="col-auto">
                            <a href="{{ route('orders.index') }}" class="btn btn-outline-secondary">
                                <i class="bi bi-x-circle me-1"></i> Clear Search
                            </a>
                        </div>
                    @endif
                </form>
            </div>

            @if(!empty($orders))

                <div class="table-responsive">

                    <table class="table table-hover align-middle mb-0">

                        <thead class="table-light">

                            <tr>

                                <th>
                                    Order
                                </th>

                                <th>
                                    Customer
                                </th>

                                <th>
                                    Date
                                </th>

                                <th>
                                    Total
                                </th>

                                <th>
                                    Financial Status
                                </th>

                                <th>
                                    Fulfillment Status
                                </th>

                                <th>
                                    Tracking
                                </th>

                                <th class="text-end">
                                    Action
                                </th>

                            </tr>

                        </thead>


                        <tbody>

                            @foreach($orders as $order)

                                @php

                                    $orderNumericId = str_replace(
                                        'gid://shopify/Order/',
                                        '',
                                        $order['id'] ?? ''
                                    );

                                    $customerName = trim(
                                        ($order['customer']['firstName'] ?? '') .
                                        ' ' .
                                        ($order['customer']['lastName'] ?? '')
                                    );

                                    $trackingInfo = [];

                                    foreach (
                                        $order['fulfillments'] ?? []
                                        as $fulfillment
                                    ) {
                                        foreach (
                                            $fulfillment['trackingInfo'] ?? []
                                            as $tracking
                                        ) {
                                            $trackingInfo[] = $tracking;
                                        }
                                    }

                                @endphp


                                <tr>

                                    {{-- Order --}}
                                    <td>

                                        <a
                                            href="{{ route(
                                                'orders.show',
                                                [
                                                    'orderId' => $orderNumericId
                                                ]
                                            ) }}"
                                            class="fw-semibold text-decoration-none">

                                            {{ $order['name'] ?? '-' }}

                                        </a>

                                    </td>


                                    {{-- Customer --}}
                                    <td>

                                        <div class="fw-semibold">

                                            {{
                                                $customerName ?: '-'
                                            }}

                                        </div>


                                        @if(!empty(
                                            $order['customer']['email']
                                        ))

                                            <div class="small text-muted">

                                                {{
                                                    $order['customer']['email']
                                                }}

                                            </div>

                                        @endif

                                    </td>


                                    {{-- Date --}}
                                    <td>

                                        <span class="small">

                                            {{
                                                $order['createdAt'] ?? '-'
                                            }}

                                        </span>

                                    </td>


                                    {{-- Total --}}
                                    <td>

                                        <strong>

                                            {{
                                                $order['totalPriceSet']
                                                    ['shopMoney']
                                                    ['currencyCode']
                                                ?? ''
                                            }}

                                            {{
                                                $order['totalPriceSet']
                                                    ['shopMoney']
                                                    ['amount']
                                                ?? '0.00'
                                            }}

                                        </strong>

                                    </td>


                                    {{-- Financial Status --}}
                                    <td>

                                        @php

                                            $financialStatus =
                                                $order[
                                                    'displayFinancialStatus'
                                                ] ?? '';

                                        @endphp


                                        @if($financialStatus === 'PAID')

                                            <span class="badge bg-success">

                                                {{ $financialStatus }}

                                            </span>

                                        @elseif(
                                            $financialStatus === 'REFUNDED'
                                        )

                                            <span class="badge bg-warning text-dark">

                                                {{ $financialStatus }}

                                            </span>

                                        @else

                                            <span class="badge bg-secondary">

                                                {{
                                                    $financialStatus ?: '-'
                                                }}

                                            </span>

                                        @endif

                                    </td>


                                    {{-- Fulfillment Status --}}
                                    <td>

                                        @php

                                            $fulfillmentStatus =
                                                $order[
                                                    'displayFulfillmentStatus'
                                                ] ?? '';

                                        @endphp


                                        @if(
                                            $fulfillmentStatus === 'FULFILLED'
                                        )

                                            <span class="badge bg-success">

                                                {{ $fulfillmentStatus }}

                                            </span>

                                        @elseif(
                                            $fulfillmentStatus === 'UNFULFILLED'
                                        )

                                            <span class="badge bg-warning text-dark">

                                                {{ $fulfillmentStatus }}

                                            </span>

                                        @else

                                            <span class="badge bg-secondary">

                                                {{
                                                    $fulfillmentStatus ?: '-'
                                                }}

                                            </span>

                                        @endif

                                    </td>


                                    {{-- Tracking --}}
                                    <td>

                                        @if(!empty($trackingInfo))

                                            @foreach(
                                                $trackingInfo
                                                as $tracking
                                            )

                                                <div class="small">

                                                    <strong>

                                                        {{
                                                            $tracking['company']
                                                            ?? '-'
                                                        }}

                                                    </strong>

                                                    <br>

                                                    <span class="text-muted">

                                                        {{
                                                            $tracking['number']
                                                            ?? '-'
                                                        }}

                                                    </span>

                                                </div>

                                            @endforeach

                                        @else

                                            <span class="text-muted">

                                                No tracking

                                            </span>

                                        @endif

                                    </td>


                                    {{-- Action --}}
                                    <td class="text-end">

                                        <a
                                            href="{{ route(
                                                'orders.show',
                                                [
                                                    'orderId' => $orderNumericId
                                                ]
                                            ) }}"
                                            class="btn btn-sm btn-outline-primary">

                                            <i class="bi bi-eye"></i>

                                            View

                                        </a>

                                    </td>

                                </tr>

                            @endforeach

                        </tbody>

                    </table>

                </div>

            @else

                <div class="text-center py-5">

                    <i
                        class="bi bi-inbox fs-1 text-muted">
                    </i>

                    <h5 class="mt-3">
                        {{ !empty($search) ? 'No matching order found' : 'No FSWarehouse orders found' }}
                    </h5>

                    <p class="text-muted mb-0">
                        @if(!empty($search))
                            No FSWarehouse order matched Shopify order number {{ $search }}. Check the order number and try again.
                        @else
                            There are currently no orders assigned to your registered fulfillment service.
                        @endif
                    </p>

                </div>

            @endif

            {{-- Cursor-based pagination (hidden for a single-order search) --}}
            @if(empty($search) && !empty($pageInfo))
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 p-3 border-top">
                    <div class="text-muted small">
                        @if(!empty($pageInfo['hasPreviousPage']) || !empty($pageInfo['hasNextPage']))
                            Browse FSWarehouse orders using the page controls.
                        @else
                            @if(!empty($orders)) Showing {{ count($orders) }} orders on this page. @endif
                        @endif
                    </div>

                    <div class="d-flex gap-2">
                        @if(!empty($previousUrl))
                            <a href="{{ $previousUrl }}" class="btn btn-outline-primary btn-sm">
                                <i class="bi bi-chevron-left me-1"></i> Previous
                            </a>
                        @else
                            <button type="button" class="btn btn-outline-secondary btn-sm" disabled>
                                <i class="bi bi-chevron-left me-1"></i> Previous
                            </button>
                        @endif

                        @if(!empty($nextUrl))
                            <a href="{{ $nextUrl }}" class="btn btn-outline-primary btn-sm">
                                Next <i class="bi bi-chevron-right ms-1"></i>
                            </a>
                        @else
                            <button type="button" class="btn btn-outline-secondary btn-sm" disabled>
                                Next <i class="bi bi-chevron-right ms-1"></i>
                            </button>
                        @endif
                    </div>
                </div>
            @endif

        </div>

    </div>

</div>

@endsection