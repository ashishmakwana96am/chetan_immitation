<?php

namespace App\Http\Controllers;

use App\Mail\OrderStatusMail;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Inventory;
use App\Models\Location;
use App\Models\Order;
use App\Models\OrderCancellationRequest;
use App\Models\OrderItem;
use App\Models\OrderPayment;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\PurchaseBillItem;
use App\Models\PurchaseItem;
use App\Models\SalePayment;
use App\Models\Setting;
use App\Models\State;
use App\Services\ActivityLogger;
use App\Services\PurchaseBatchService;
use App\Services\WhatsAppCloudService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;

class SaleController extends Controller
{
    public function index()
    {
        $this->authorize('view sales');
        $user = auth()->user();
        $isRestricted = $user->location_id && !$user->hasRole('super-admin');
        $isSuperAdmin = $user->hasRole('super-admin');
        if ($isRestricted) {
            $locations = Location::where('id', $user->location_id)->get();
        } else {
            $locations = Location::orderBy('name')->get();
        }
        return view('sales.index', compact('locations', 'isRestricted', 'isSuperAdmin'));
    }

    public function data(Request $request)
    {
        $this->authorize('view sales');

        $user = auth()->user();
        $isSuperAdmin = $user->hasRole('super-admin');
        $canReturnSales = $user->can('return sales');

        $tab = $request->input('tab', 'active');
        $isReturnedTab = ($tab === 'returned' && $canReturnSales);

        $query = Order::query()
            ->where('order_type', 'sale')
            ->when($isReturnedTab, function ($q) {
                $q->where('status', Order::STATUS_CANCELLED);
            }, function ($q) {
                $q->where('status', '!=', Order::STATUS_CANCELLED);
            })
            ->when($user->location_id && !$isSuperAdmin, fn($q) => $q->where('location_id', $user->location_id))
            ->when($request->location_id, function ($q) use ($request) {
                $q->where('location_id', $request->location_id);
            })
            ->when($request->status, function ($q) use ($request) {
                $q->where('status', $request->status);
            })
            ->when($request->payment_status, function ($q) use ($request) {
                $q->where('payment_status', $request->payment_status);
            })
            ->when($request->source, function ($q) use ($request) {
                $q->where('source', $request->source);
            })
            ->when($request->filled('is_gst'), function ($q) use ($request) {
                $q->where('is_gst', $request->is_gst);
            })
            ->when($request->product_id, function ($q) use ($request) {
                $q->whereHas('items', function ($sub) use ($request) {
                    $sub->where('product_id', $request->product_id);
                });
            })
            ->when($request->start_date, function ($q) use ($request) {
                $q->whereDate('created_at', '>=', $request->start_date);
            })
            ->when($request->end_date, function ($q) use ($request) {
                $q->whereDate('created_at', '<=', $request->end_date);
            })
            ->when($request->input('search.value'), function ($q, $search) {
                $q->where(function ($sub) use ($search) {
                    $sub->where('order_no', 'like', "%{$search}%")
                        ->orWhereHas('customer', fn($cq) => $cq->where('name', 'like', "%{$search}%"))
                        ->orWhereHas('location', fn($lq) => $lq->where('name', 'like', "%{$search}%"));
                });
            });

        $recordsTotal = Order::where('order_type', 'sale')
            ->when($isReturnedTab, fn($q) => $q->where('status', Order::STATUS_CANCELLED), fn($q) => $q->where('status', '!=', Order::STATUS_CANCELLED))
            ->when($user->location_id && !$isSuperAdmin, fn($q) => $q->where('location_id', $user->location_id))
            ->count();
        $recordsFiltered = (clone $query)->count();

        $returnedCount = $canReturnSales ? Order::where('order_type', 'sale')
            ->where('status', Order::STATUS_CANCELLED)
            ->when($user->location_id && !$isSuperAdmin, fn($q) => $q->where('location_id', $user->location_id))
            ->count() : 0;

        $start = (int) $request->input('start', 0);
        $length = (int) $request->input('length', 25);
        if ($length <= 0) {
            $length = 25;
        }

        $orderColumnMap = $isSuperAdmin ? [
            1 => 'order_no',
            2 => 'customer',
            3 => 'location',
            5 => 'final_amount',
            11 => 'created_at',
        ] : [
            1 => 'order_no',
            2 => 'customer',
            4 => 'final_amount',
            10 => 'created_at',
        ];

        $orderArr = $request->input('order', []);
        $sortKey = 'created_at';
        $sortDir = 'desc';
        if (!empty($orderArr) && isset($orderArr[0]['column'], $orderArr[0]['dir'])) {
            $colIdx = (int) $orderArr[0]['column'];
            $dir = strtolower($orderArr[0]['dir']) === 'asc' ? 'asc' : 'desc';
            if (isset($orderColumnMap[$colIdx])) {
                $sortKey = $orderColumnMap[$colIdx];
                $sortDir = $dir;
            }
        }

        if ($sortKey === 'customer') {
            $query->leftJoin('customers as cust', 'orders.customer_id', '=', 'cust.id')
                  ->select('orders.*')
                  ->orderBy('cust.name', $sortDir);
        } elseif ($sortKey === 'location') {
            $query->leftJoin('locations as loc', 'orders.location_id', '=', 'loc.id')
                  ->select('orders.*')
                  ->orderBy('loc.name', $sortDir);
        } elseif ($sortKey === 'order_no') {
            $query->orderByRaw("LENGTH(orders.order_no) {$sortDir}")
                  ->orderBy("orders.order_no", $sortDir);
        } else {
            $query->orderBy("orders.{$sortKey}", $sortDir);
        }

        $orders = $query
            ->with(['customer', 'location', 'user', 'items.product', 'cancellationRequest'])
            ->skip($start)
            ->take($length)
            ->get();

        $canEdit = auth()->user()->can('edit sales');
        $canReturnSales = auth()->user()->can('return sales');
        $canEditSalesStatus = auth()->user()->can('edit sales status');
        $canEditSalesPaymentStatus = auth()->user()->can('edit sales payment status');
        $canDownloadSales = auth()->user()->can('download sales');
        $canDelete = auth()->user()->can('delete sales');

        $productIds = $orders->flatMap(fn($o) => $o->items->pluck('product_id'))->filter()->unique()->values();
        $inventoryByProduct = Inventory::whereIn('product_id', $productIds)
            ->with('location')
            ->get()
            ->groupBy('product_id');

        $statusColors = [
            1 => 'bg-label-secondary',
            2 => 'bg-label-success',
            3 => 'bg-label-info',
            4 => 'bg-label-warning',
            5 => 'bg-label-success',
            6 => 'bg-label-danger',
        ];
        $statusLabels = [
            1 => 'Pending',
            2 => 'Approve',
            3 => 'Shipped',
            4 => 'Out for delivery',
            5 => 'Delivered',
            6 => 'Cancelled',
        ];

        $paymentColors = [
            1 => 'bg-label-warning',
            2 => 'bg-label-info',
            3 => 'bg-label-primary',
        ];
        $paymentLabels = [
            1 => 'Pending',
            2 => 'Paid',
            3 => 'Partially Paid',
        ];

        $data = $orders->map(function ($order, $index) use ($canEdit, $canReturnSales, $canEditSalesStatus, $canEditSalesPaymentStatus, $canDownloadSales, $canDelete, $statusColors, $statusLabels, $paymentColors, $paymentLabels, $inventoryByProduct, $start, $isReturnedTab) {
            $cancellationRequested = false;
            $cancellationWarningHtml = '';
            if ($order->cancellationRequest && $order->cancellationRequest->status === 'pending') {
                $cancellationRequested = true;
                $cancellationWarningHtml = ' <i class="ti ti-alert-triangle text-danger fs-5 align-middle cursor-pointer" data-bs-toggle="tooltip" data-bs-html="true" data-bs-placement="top" title="Cancellation Requested: ' . e($order->cancellationRequest->cancellation_reason) . '"></i>';
            }

            $stockWarningHtml = '';
            $isFallbackOrder = !$order->is_default;

            if ($isFallbackOrder && (int) $order->status === Order::STATUS_PENDING) {
                $issueBlocks = [];
                foreach ($order->items as $item) {
                    $invRows = $inventoryByProduct->get($item->product_id, collect());
                    $qtyAtLocation = (int) ($invRows->firstWhere('location_id', $order->location_id)->quantity ?? 0);
                    $otherLocations = $invRows
                        ->where('location_id', '!=', $order->location_id)
                        ->filter(fn($inv) => $inv->quantity > 0)
                        ->map(fn($inv) => ['name' => $inv->location->name ?? 'Unknown', 'qty' => (int) $inv->quantity]);

                    if ($qtyAtLocation < $item->quantity) {
                        $otherRows = $otherLocations
                            ->map(function ($d) {
                                return "<div class='sw-branch'><span>" . e($d['name']) . "</span><span class='sw-qty'>" . $d['qty'] . '</span></div>';
                            })
                            ->implode('');

                        $availabilitySection = $otherRows !== ''
                            ? "<div class='sw-subtitle'>Available in other branches</div>" . $otherRows
                            : "<div class='sw-empty'>Not available in any other branch</div>";

                        $issueBlocks[] = "<div class='sw-item'>"
                            . "<div class='sw-title'><i class='ti ti-box'></i>" . e($item->product->name ?? 'Product') . '</div>'
                            . "<div class='sw-status'><i class='ti ti-alert-circle'></i>Not available at this location</div>"
                            . $availabilitySection
                            . '</div>';
                    }
                }

                if (!empty($issueBlocks)) {
                    $tooltipHtml = implode('', $issueBlocks);
                    $stockWarningHtml = ' <i class="ti ti-alert-triangle text-warning fs-5 align-middle cursor-pointer" data-bs-toggle="tooltip" data-bs-html="true" data-bs-placement="top" data-bs-custom-class="stock-warning-tooltip" title="' . e($tooltipHtml) . '"></i>';
                }
            }

            $status = '<span class="badge ' . ($statusColors[$order->status] ?? 'bg-label-secondary') . '">' . ($statusLabels[$order->status] ?? ucfirst($order->status)) . '</span>';
            if ($order->status == 6 && !empty($order->cancellation_reason)) {
                $status .= ' <i class="fas fa-info-circle text-danger fs-5 ms-1 align-middle cursor-pointer" data-bs-toggle="tooltip" data-bs-placement="top" title="' . e($order->cancellation_reason) . '"></i>';
            }
            $paymentStatus = '<span class="badge ' . ($paymentColors[$order->payment_status] ?? 'bg-label-secondary') . '">' . ($paymentLabels[$order->payment_status] ?? ucfirst($order->payment_status)) . '</span>';

            $actions = '<div class="dropdown table-action-dropdown">';
            $actions .= '<button class="btn btn-sm btn-label-primary action-dropdown-btn dropdown-toggle" data-bs-toggle="dropdown" data-bs-boundary="viewport" aria-expanded="false"><span>Actions</span></button>';
            $actions .= '<div class="dropdown-menu dropdown-menu-end action-dropdown-menu m-0">';
            $actions .= '<a href="' . route('admin.sales.show', $order) . '" class="dropdown-item"><i class="ti ti-eye me-2"></i>View</a>';

            if (!$isReturnedTab && (int) $order->status !== Order::STATUS_CANCELLED) {
                if ($canDownloadSales) {
                    if (($order->source ?? 'POS') === 'ONLINE') {
                        $actions .= '<a href="' . route('admin.sales.pdf', $order) . '" class="dropdown-item" target="_blank"><i class="ti ti-file-text me-2"></i>Invoice</a>';
                        $actions .= '<a href="' . route('admin.sales.label', [$order, 'auto_print' => 1]) . '" class="dropdown-item" target="_blank"><i class="ti ti-printer me-2"></i>Print Label</a>';
                    } else {
                        $actions .= '<a href="' . route('admin.sales.thermal', [$order, 'auto_print' => 1]) . '" class="dropdown-item" target="_blank"><i class="ti ti-printer me-2"></i>Invoice</a>';
                        if ($order->is_gst) {
                            $actions .= '<a href="' . route('admin.sales.tax-invoice', [$order, 'auto_print' => 1]) . '" class="dropdown-item" target="_blank"><i class="ti ti-file-text me-2"></i>Tax Invoice</a>';
                        }
                        if ($order->is_shipping || (float)$order->shipping_charge > 0 || $order->customer_address_id) {
                            $actions .= '<a href="' . route('admin.sales.label', [$order, 'auto_print' => 1]) . '" class="dropdown-item" target="_blank"><i class="ti ti-printer me-2"></i>Print Label</a>';
                        }
                    }
                }
                $isEditable = ($order->source ?? 'POS') === 'POS' &&
                    in_array((int) $order->status, [Order::STATUS_PENDING, Order::STATUS_APPROVE], true) &&
                    !$cancellationRequested;
                $canEditRecord = $canEdit && can_modify_past_date_record($order->created_at);
                $canEditSalesStatusRecord = $canEditSalesStatus && can_modify_past_date_record($order->created_at);
                $canEditSalesPaymentStatusRecord = $canEditSalesPaymentStatus;
                $canDeleteRecord = $canDelete && can_modify_past_date_record($order->created_at);

                if ($canEditRecord && $isEditable) {
                    $actions .= '<a href="' . route('admin.sales.edit', $order) . '" class="dropdown-item"><i class="ti ti-pencil me-2"></i>Edit</a>';
                }

                if ($canReturnSales && ($order->source ?? 'POS') !== 'ONLINE' && can_modify_past_date_record($order->created_at)) {
                    $actions .= '<a href="javascript:void(0);" class="dropdown-item text-warning return-sale-btn" data-url="' . route('admin.sales.return', $order) . '" data-order-no="' . e($order->order_no) . '"><i class="ti ti-rotate-clockwise me-2"></i>Return</a>';
                }

                $showStatusOption = true;
                $showPaymentOption = true;
                $sourceVal = $order->source ?? 'POS';

                if ($sourceVal === 'POS') {
                    if ($order->status == 2) {
                        $showStatusOption = false;
                    }
                    if ($order->payment_status == 2) {
                        $showPaymentOption = false;
                    }
                } elseif ($sourceVal === 'ONLINE') {
                    if (in_array($order->status, [5, 6])) {
                        $showStatusOption = false;
                    }
                    if ($order->payment_status == 2) {
                        $showPaymentOption = false;
                    }
                }

                if ($canEditSalesStatusRecord && $showStatusOption) {
                    $actions .= '<button class="dropdown-item change-sale-status-btn" data-url="' . route('admin.sales.status', $order) . '" data-current="' . $order->status . '" data-source="' . ($order->source ?? 'POS') . '" data-shipped-url="' . e($order->shipped_client_url ?? '') . '" data-tracking-id="' . e($order->tracking_id ?? '') . '" data-cancel-reason="' . e($order->cancellation_reason ?? '') . '"><i class="ti ti-adjustments-horizontal me-2"></i>Update Status</button>';
                }
                if ($canEditSalesPaymentStatusRecord && $showPaymentOption) {
                    $actions .= '<button class="dropdown-item change-payment-status-btn" data-url="' . route('admin.sales.status', $order) . '" data-history-url="' . route('admin.sales.payment-history', $order) . '" data-current="' . $order->payment_status . '" data-amount="' . $order->final_amount . '"><i class="ti ti-credit-card me-2"></i>Update Payment Status</button>';
                }
                if ($canDeleteRecord) {
                    $actions .= '<div class="dropdown-divider"></div>';
                    $actions .= '<a href="javascript:void(0);" class="dropdown-item text-danger" data-common-delete="' . route('admin.sales.destroy', $order) . '"><i class="ti ti-trash me-2"></i>Delete</a>';
                }
            }
            $actions .= '</div></div>';
            $sourceVal = $order->source ?? 'POS';
            $sourceBadge = $sourceVal === 'ONLINE'
                ? '<span class="badge bg-label-success">ONLINE</span>'
                : '<span class="badge bg-label-info">POS</span>';

            $rowNumber = $start + $index + 1;
            $indexHtml = '<span class="d-inline-flex align-items-center gap-1 text-nowrap">' . $rowNumber . $stockWarningHtml . $cancellationWarningHtml . '</span>';

            return [
                'cancellation_requested' => $cancellationRequested,
                'cancellation_warning' => $cancellationWarningHtml,
                'index' => $indexHtml,
                'is_default' => (bool) $order->is_default,
                'stock_warning' => $stockWarningHtml,
                'order_no' => '<code>' . $order->order_no . '</code>' . ($order->is_gst ? ' <span class="badge bg-label-success ms-1 fs-tiny" style="font-size: 0.65rem;">GST</span>' : ''),
                'raw_order_no' => $order->order_no,
                'customer' => $order->customer->name ?? '<span class="text-muted">Walk-in</span>',
                'location' => $order->location->name ?? '-',
                'source' => $sourceBadge,
                'final_amount' => format_price($order->final_amount),
                'status' => $status,
                'payment_status' => $paymentStatus,
                'payment_method' => match (strtolower((string) ($order->payment_method ?? ''))) {
                    'online_cash' => 'Online + Cash',
                    'cod'         => 'COD',
                    'upi'         => 'UPI',
                    ''            => '-',
                    default       => ucwords(str_replace('_', ' + ', (string) $order->payment_method)),
                },
                'date_group' => $order->created_at->format('d M Y'),
                'date_sort' => $order->created_at->format('YmdHis'),
                'actions' => $actions,
            ];
        });

        return response()->json([
            'draw' => (int) $request->input('draw', 1),
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'returned_count' => $returnedCount,
            'data' => $data,
        ])
        ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
        ->header('Pragma', 'no-cache')
        ->header('Expires', 'Sat, 01 Jan 2000 00:00:00 GMT');
    }

    public function create()
    {
        $this->authorize('create sales');
        $user = auth()->user();
        $isRestricted = $user->location_id && !$user->hasRole('super-admin');
        $customers = Customer::where('status', 1)
            ->with('addresses')
            ->when($isRestricted, fn($q) => $q->where('location_id', $user->location_id))
            ->orderBy('name')->get();
        if ($isRestricted) {
            $locations = Location::where('id', $user->location_id)->get();
        } else {
            $locations = Location::where('status', 1)->orderBy('name')->get();
        }
        $orderNo = generate_invoice_no('SA', Order::class, 'order_no');
        $defaultLocationId = $isRestricted ? $user->location_id : null;
        $states = State::where('status', State::STATUS_ACTIVE)->orderBy('name')->get();
        return view('sales.create', compact('customers', 'locations', 'states', 'orderNo', 'isRestricted', 'defaultLocationId'));
    }

    public function store(Request $request)
    {
        $this->authorize('create sales');

        $authUser = auth()->user();
        $isRestricted = $authUser->location_id && !$authUser->hasRole('super-admin');
        if ($isRestricted && (int) $request->location_id !== (int) $authUser->location_id) {
            return response()->json([
                'status' => 'error',
                'message' => 'You can only create sales for your assigned location.',
            ], 403);
        }

        $validator = Validator::make($request->all(), [
            'location_id' => ['required', 'exists:locations,id'],
            'customer_id' => [
                'required',
                function ($attribute, $value, $fail) {
                    if ($value !== '0' && !\DB::table('customers')->where('id', $value)->exists()) {
                        $fail('The selected customer is invalid.');
                    }
                }
            ],
            'customer_address_id' => ['nullable', 'exists:customer_addresses,id'],
            'paid_cash_amount' => ['required_if:payment_status,2,3', 'nullable', 'numeric', 'min:0'],
            'paid_online_amount' => ['required_if:payment_status,2,3', 'nullable', 'numeric', 'min:0'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'exists:products,id'],
            'items.*.product_variant_id' => ['nullable', 'exists:product_variants,id'],
            'items.*.pair_type' => ['nullable', 'string', 'in:single,pair'],
            'items.*.custom_size_value' => ['nullable', 'numeric', 'min:0.01'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.price' => ['required', 'numeric', 'min:0.01'],
            'items.*.discount_type' => ['nullable', 'string', 'in:flat,percentage'],
            'items.*.discount_value' => ['nullable', 'numeric', 'min:0'],
            'discount_type' => ['nullable', 'string', 'in:flat,percentage,MANUAL,COUPON'],
            'discount_value' => ['nullable', 'numeric', 'min:0'],
            'order_discount_type' => ['nullable', 'string', 'in:flat,percentage'],
            'order_discount_value' => ['nullable', 'numeric', 'min:0'],
            'use_credit_balance' => ['nullable', 'boolean'],
            'is_shipping' => ['nullable', 'boolean'],
            'shipping_charge' => ['nullable', 'numeric', 'min:0'],
            'status' => ['nullable', 'integer', 'in:1,2'],
            'payment_status' => ['nullable', 'integer', 'in:1,2,3'],
            'source' => ['nullable', 'string', 'in:POS,ONLINE'],
            'coupon_id' => ['nullable', 'exists:coupons,id'],
        ], [], [
            'location_id' => 'location',
            'customer_id' => 'customer',
            'customer_address_id' => 'shipping address',
            'coupon_id'   => 'coupon',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => $validator->errors(),
            ], 422);
        }

        if ($request->boolean('is_shipping')) {
            if (empty($request->customer_id) || $request->customer_id === '0') {
                return response()->json([
                    'status' => 'error',
                    'message' => ['customer_id' => ['Shipping cannot be applied to Walk-in customer. Please select a customer.']],
                ], 422);
            }
            $customer = Customer::with('addresses')->find($request->customer_id);
            $selectedAddress = null;
            if ($request->filled('customer_address_id')) {
                $selectedAddress = CustomerAddress::where('customer_id', $request->customer_id)->where('id', $request->customer_address_id)->first();
            }
            if (!$selectedAddress && $customer) {
                $selectedAddress = $customer->addresses()->first();
            }

            if (!$selectedAddress || empty(trim($selectedAddress->address ?? '')) || empty(trim($selectedAddress->state ?? ''))) {
                return response()->json([
                    'status' => 'error',
                    'message' => ['customer_address_id' => ['Customer address and state are mandatory when shipping is enabled. Please update customer details.']],
                ], 422);
            }

            $shippingCharge = (float) $request->input('shipping_charge', 0);
            if ($shippingCharge <= 0) {
                return response()->json([
                    'status' => 'error',
                    'message' => ['shipping_charge' => ['Shipping charge must be greater than 0 when shipping is enabled.']],
                ], 422);
            }
        }

        if ((int) ($request->payment_status ?? 0) === Order::PAYMENT_STATUS_PARTIAL) {
            $paidCash = (float) ($request->paid_cash_amount ?? 0);
            $paidOnline = (float) ($request->paid_online_amount ?? 0);
            if (($paidCash + $paidOnline) <= 0) {
                return response()->json([
                    'status' => 'error',
                    'message' => ['paid_cash_amount' => ['Paid amount must be greater than 0 for Partially Paid status.']],
                ], 422);
            }
        }

        if ($request->customer_id === '0' || $request->customer_id === '') {
            $request->merge(['customer_id' => null]);
        }

        $isApprove = ($request->status ?? 2) == 2;

        $customSizeError = $this->getCustomSizeError($request->items);
        if ($customSizeError) {
            return response()->json([
                'status' => 'error',
                'message' => ['items' => [$customSizeError]],
            ], 422);
        }

        $minPriceError = $this->getMinPriceError(
            $request->items,
            $request->order_discount_type ?? 'flat',
            (float) ($request->order_discount_value ?? 0)
        );
        if ($minPriceError) {
            return response()->json([
                'status' => 'error',
                'message' => ['items' => [$minPriceError]],
            ], 422);
        }

        if ($isApprove) {
            $stockError = $this->getStockError($request->items, (int) $request->location_id);
            if ($stockError) {
                return response()->json([
                    'status' => 'error',
                    'message' => ['items' => [$stockError]],
                ], 422);
            }
        }

        $order = null;
        try {
            $order = DB::transaction(function () use ($request, $isApprove) {
                $totalAmount = 0.0;
                $itemsData = [];

            foreach ($request->items as $itemData) {
                $qty = (int) $itemData['quantity'];
                $price = (float) $itemData['price'];
                $mrp = (isset($itemData['mrp']) && is_numeric($itemData['mrp']) && (float) $itemData['mrp'] > 0)
                    ? (float) $itemData['mrp']
                    : $price;
                $discType = $itemData['discount_type'] ?? null;
                $discVal = (float) ($itemData['discount_value'] ?? 0);

                $basePrice = $mrp > 0 ? $mrp : $price;
                $subtotal = $basePrice * $qty;
                $discAmount = 0.0;

                if ($discType === 'flat') {
                    $discAmount = $discVal;
                } elseif ($discType === 'percentage') {
                    $discAmount = $subtotal * ($discVal / 100);
                }

                if ($discAmount > $subtotal) {
                    $discAmount = $subtotal;
                }

                $itemTotal = $subtotal - $discAmount;
                $totalAmount += $itemTotal;

                $pairType = $itemData['pair_type'] ?? 'single';
                $customSizeVal = (isset($itemData['custom_size_value']) && $itemData['custom_size_value'] !== '') ? (float) $itemData['custom_size_value'] : null;
                $physicalQty = ($customSizeVal !== null && $customSizeVal > 0) ? ($qty * $customSizeVal) : ($pairType === 'pair' ? ($qty * 2.0) : (float) $qty);

                $purchaseItemId = !empty($itemData['purchase_item_id']) ? (int) $itemData['purchase_item_id'] : null;
                $unitPurchasePrice = (isset($itemData['purchase_price']) && is_numeric($itemData['purchase_price']) && (float)$itemData['purchase_price'] > 0)
                    ? (float) $itemData['purchase_price']
                    : ($purchaseItemId ? (float) (PurchaseItem::where('id', $purchaseItemId)->value('purchase_price') ?? PurchaseBillItem::where('id', $purchaseItemId)->value('purchase_price')) : null);

                $batchAlloc = PurchaseBatchService::calculateTotalCostPrice(
                    (int) $itemData['product_id'],
                    !empty($itemData['product_variant_id']) ? (int) $itemData['product_variant_id'] : null,
                    (int) $request->location_id,
                    $physicalQty,
                    $purchaseItemId,
                    $unitPurchasePrice
                );

                $productObj = Product::find($itemData['product_id']);
                $purchasePrice = $batchAlloc['total_cost'];
                if ($purchasePrice <= 0 && $unitPurchasePrice > 0) {
                    $purchasePrice = (float) $unitPurchasePrice;
                }
                
                if ($productObj && $productObj->pair_product && !empty($productObj->custom_sizes)) {
                    $maxSize = (float) (collect($productObj->custom_sizes)->pluck('size')->map(fn($s) => (float)$s)->max() ?: 1.0);
                    if ($maxSize > 0) {
                        $soldSize = ($customSizeVal !== null && $customSizeVal > 0) ? $customSizeVal : 2.0;
                        $purchasePrice = round(($purchasePrice / $maxSize) * $soldSize * $qty, 2);
                    } else {
                        $purchasePrice = round($purchasePrice * $qty, 2);
                    }
                } else {
                    $purchasePrice = round($purchasePrice * $qty, 2);
                }
                $purchaseItemId = $batchAlloc['primary_purchase_item_id'];

                $itemsData[] = [
                    'product_id' => $itemData['product_id'],
                    'product_variant_id' => $itemData['product_variant_id'] ?? null,
                    'purchase_item_id' => $purchaseItemId,
                    'purchase_price' => $purchasePrice,
                    'pair_type' => $itemData['pair_type'] ?? 'single',
                    'custom_size_value' => (isset($itemData['custom_size_value']) && $itemData['custom_size_value'] !== '') ? (float) $itemData['custom_size_value'] : null,
                    'mrp' => $mrp,
                    'quantity' => $qty,
                    'price' => $price,
                    'discount_type' => $discType,
                    'discount_value' => $discVal,
                    'discount_amount' => $discAmount,
                    'total' => $itemTotal,
                ];
            }

            $discVal = (float) ($request->order_discount_value ?? 0);
            $discType = $discVal > 0 ? ($request->order_discount_type ?? 'flat') : null;

            $orderDiscountAmount = 0.0;
            if ($discVal > 0) {
                if ($discType === 'flat') {
                    $orderDiscountAmount = $discVal;
                } else if ($discType === 'percentage') {
                    $orderDiscountAmount = $totalAmount * ($discVal / 100);
                }
            }

            if ($orderDiscountAmount > $totalAmount) {
                $orderDiscountAmount = $totalAmount;
            }

            $finalAmount = $totalAmount - $orderDiscountAmount;

            $source = $request->input('source', 'POS');
            $isGst = $request->boolean('is_gst');
            if ($source === 'ONLINE') {
                $isGst = false;
            }
            $taxAmount = 0.0;
            $orderPrefix = 'SA';

            if ($isGst) {
                $orderPrefix = 'GS';
                $gstRate = (float) Setting::getValue('purchase_gst_rate', 3);
                $halfRate = $gstRate / 2;
                $cgst = round($finalAmount * ($halfRate / 100), 2);
                $sgst = round($finalAmount * ($halfRate / 100), 2);
                $taxAmount = $cgst + $sgst;
            }

            $isShipping = $request->boolean('is_shipping');
            $shippingCharge = 0.0;
            $resolvedAddressId = null;
            if ($isShipping) {
                if ($request->customer_id) {
                    $customerObj = Customer::with('addresses')->find($request->customer_id);
                    $selectedAddress = null;
                    if ($request->filled('customer_address_id')) {
                        $selectedAddress = CustomerAddress::where('customer_id', $request->customer_id)->where('id', $request->customer_address_id)->first();
                    }
                    if (!$selectedAddress && $customerObj) {
                        $selectedAddress = $customerObj->addresses()->first();
                    }

                    if ($selectedAddress) {
                        $resolvedAddressId = $selectedAddress->id;
                    }
                }
                $shippingCharge = max(0, (float) $request->input('shipping_charge', 0));
            }

            $grandTotal = round($finalAmount + $taxAmount + $shippingCharge);

            $useCreditBalance = $request->boolean('use_credit_balance', false);

            [$cappedStatus, $cappedCashInput, $cappedOnlineInput] = $this->capPaymentToCustomerBalance(
                $request->customer_id,
                (int) ($request->payment_status ?? Order::PAYMENT_STATUS_PAID),
                $grandTotal,
                (float) ($request->paid_cash_amount ?? 0),
                (float) ($request->paid_online_amount ?? 0),
                0.0,
                $useCreditBalance
            );

            [$paymentMethod, $paidCash, $paidOnline] = $this->resolvePaymentSplit(
                $cappedStatus,
                $grandTotal,
                $cappedCashInput,
                $cappedOnlineInput
            );

            $order = Order::create([
                'customer_id' => $request->customer_id,
                'customer_address_id' => $resolvedAddressId,
                'location_id' => $request->location_id,
                'user_id' => auth()->id(),
                'order_no' => generate_invoice_no($orderPrefix, Order::class, 'order_no'),
                'order_type' => 'sale',
                'status' => $request->status ?? 2,
                'payment_status' => $cappedStatus,
                'use_credit_balance' => $useCreditBalance,
                'payment_method' => $paymentMethod,
                'paid_cash_amount' => $paidCash,
                'paid_online_amount' => $paidOnline,
                'is_gst' => $isGst,
                'tax_amount' => $taxAmount,
                'is_shipping' => $isShipping,
                'shipping_charge' => $shippingCharge,
                'final_amount' => $grandTotal,
                'source' => $source,
                'order_discount_type' => $discType,
                'order_discount_value' => $discVal,
                'discount_type' => in_array($request->discount_type, ['MANUAL', 'COUPON']) ? $request->discount_type : 'MANUAL',
                'coupon_id' => $request->input('coupon_id', null),
            ]);

            if ($request->filled('order_date') && (auth()->user()->hasRole('super-admin') || auth()->user()->can('edit past date records'))) {
                $timeStr = now()->format('H:i:s');
                try {
                    $orderDate = Carbon::createFromFormat('d-m-Y H:i:s', trim($request->order_date) . ' ' . $timeStr);
                } catch (\Throwable $e) {
                    $orderDate = Carbon::parse(trim($request->order_date) . ' ' . $timeStr);
                }
                DB::table('orders')->where('id', $order->id)->update(['created_at' => $orderDate->toDateTimeString()]);
            }

            $storePaidTotal = $paidCash + $paidOnline;
            if ($storePaidTotal > 0 && $cappedStatus !== Order::PAYMENT_STATUS_PENDING) {
                $sp = SalePayment::create([
                    'order_id'       => $order->id,
                    'location_id'    => $order->location_id,
                    'amount'         => $storePaidTotal,
                    'cash_amount'    => $paidCash,
                    'online_amount'  => $paidOnline,
                    'payment_method' => $paymentMethod,
                    'created_by'     => auth()->id(),
                ]);
                if (isset($orderDate)) {
                    DB::table('sale_payments')->where('id', $sp->id)->update(['created_at' => $orderDate->toDateTimeString()]);
                }
            }

            foreach ($itemsData as $item) {
                OrderItem::create([
                    'order_id' => $order->id,
                    'product_id' => $item['product_id'],
                    'product_variant_id' => $item['product_variant_id'],
                    'purchase_item_id' => $item['purchase_item_id'],
                    'purchase_price' => $item['purchase_price'],
                    'pair_type' => $item['pair_type'],
                    'custom_size_value' => $item['custom_size_value'],
                    'mrp' => $item['mrp'],
                    'quantity' => $item['quantity'],
                    'price' => $item['price'],
                    'discount_type' => $item['discount_type'],
                    'discount_value' => $item['discount_value'],
                    'discount_amount' => $item['discount_amount'],
                    'total' => $item['total'],
                ]);

                if ($isApprove) {
                    $stockDeduct = (int) round($item['quantity'] * $this->stockMultiplierFor((int) $item['product_id'], $item['pair_type'], $item['custom_size_value']));
                    $this->logInventoryChange((int) $item['product_id'], (int) $request->location_id, -$stockDeduct, 'Stock deducted for new sale #' . $order->order_no);
                    $unitPrice = $stockDeduct > 0 ? ((float)$item['purchase_price'] / $stockDeduct) : (float)$item['purchase_price'];
                    PurchaseBatchService::deductBatchStock((int)$request->location_id, (int)$item['product_id'], !empty($item['product_variant_id']) ? (int)$item['product_variant_id'] : null, $unitPrice, (float)$stockDeduct);
                }
            }

            return $order;
        });
    } catch (\Throwable $e) {
        return response()->json([
            'status' => 'error',
            'message' => ['items' => ['Something went wrong. Please try again.']],
        ], 422);
    }

    if ($request->boolean('send_whatsapp') || $request->input('send_whatsapp') == '1') {
        $pdfPath = $this->generateAndStoreThermalPdf($order);
        app(WhatsAppCloudService::class)->sendSalesInvoice($order, $pdfPath);
    }

    return response()->json(['status' => 'success', 'message' => 'Sale created successfully.', 'id' => $order->id]);
}

    public function show(Order $sale)
    {
        $this->authorize('view sales');

        // Prevent location user from viewing other locations' sales
        if (auth()->user()->location_id && !auth()->user()->hasRole('super-admin') && $sale->location_id !== auth()->user()->location_id) {
            abort(403);
        }

        $sale->load(['customer', 'location', 'user', 'coupon', 'customerAddress', 'items.product.variants.attributeValue.attribute', 'items.product.primaryImage', 'items.variant' => fn ($q) => $q->withTrashed()->with('attributeValue.attribute'), 'payment', 'cancellationRequest']);
        return view('sales.show', ['order' => $sale]);
    }

    public function destroy(Order $sale)
    {
        $this->authorize('delete sales');

        if (!can_modify_past_date_record($sale->created_at)) {
            return response()->json([
                'status' => 'error',
                'message' => 'You do not have permission to delete past date records.',
            ], 403);
        }

        if ($sale->order_type !== 'sale') {
            abort(404);
        }

        $user = auth()->user();
        if ($user->location_id && !$user->hasRole('super-admin') && $sale->location_id !== $user->location_id) {
            abort(403);
        }

        $orderNo = $sale->order_no;
        $oldStatus = (int) $sale->status;
        $stockAdjustedStatuses = [Order::STATUS_APPROVE, Order::STATUS_SHIPPED, Order::STATUS_OUT_FOR_DELIVERY, Order::STATUS_DELIVERED];

        DB::transaction(function () use ($sale, $stockAdjustedStatuses) {
            if (in_array((int) $sale->status, $stockAdjustedStatuses, true)) {
                foreach ($sale->items as $item) {
                    $stockRestore = (int) round($item->quantity * $this->stockMultiplierFor((int) $item->product_id, $item->pair_type, $item->custom_size_value));
                    $this->logInventoryChange((int) $item->product_id, (int) $sale->location_id, $stockRestore, 'Stock restored for deleted sale #' . $sale->order_no);
                    $unitPrice = $stockRestore > 0 ? ((float)$item->purchase_price / $stockRestore) : (float)$item->purchase_price;
                    PurchaseBatchService::addBatchStock((int)$sale->location_id, (int)$item->product_id, !empty($item->product_variant_id) ? (int)$item->product_variant_id : null, $item->purchase_item_id, $unitPrice, (float)$stockRestore);
                }
            }

            $sale->items()->delete();
            $sale->salePayments()->delete();
            $sale->delete();
        });

        ActivityLogger::log('Sales', 'delete', $sale, ['status' => $oldStatus], null, 'Sale #' . $orderNo . ' deleted');

        return response()->json([
            'status'  => 'success',
            'message' => 'Sale #' . $orderNo . ' deleted successfully.',
        ]);
    }

    public function pdf(Order $sale)
    {
        $this->authorize('view sales');

        if (auth()->user()->location_id && !auth()->user()->hasRole('super-admin') && $sale->location_id !== auth()->user()->location_id) {
            abort(403);
        }

        if (request()->boolean('auto_print') && !request()->boolean('stream')) {
            return view('sales.pdf-print-wrapper', [
                'title' => 'Sale Invoice ' . $sale->order_no,
                'pdfUrl' => route('admin.sales.pdf', [$sale, 'auto_print' => 1, 'stream' => 1]),
            ]);
        }

        $sale->load(['customer', 'location', 'user', 'coupon', 'customerAddress', 'items.product.variants.attributeValue.attribute', 'payment', 'cancellationRequest']);

        $pdf = Pdf::loadView('sales.pdf', ['order' => $sale])
            ->setPaper('a4', 'portrait');

        ActivityLogger::log('Sales', 'export', $sale, null, null, 'Invoice PDF exported for sale #' . $sale->order_no);

        if (request()->boolean('stream')) {
            return $pdf->stream('sale-' . $sale->order_no . '.pdf');
        }

        return $pdf->download('sale-' . $sale->order_no . '.pdf');
    }

    public function thermal(Order $sale)
    {
        $this->authorize('view sales');

        if (auth()->user()->location_id && !auth()->user()->hasRole('super-admin') && $sale->location_id !== auth()->user()->location_id) {
            abort(403);
        }

        if (request()->boolean('auto_print') && !request()->boolean('stream')) {
            return view('sales.pdf-print-wrapper', [
                'title' => 'Thermal Receipt ' . $sale->order_no,
                'pdfUrl' => route('admin.sales.thermal', [$sale, 'stream' => 1]),
            ]);
        }

        $sale->load(['customer', 'location', 'customerAddress', 'items.product.subCategory', 'items.product.category']);

        $height = $this->measureThermalHeight($sale);

        $pdf = Pdf::loadView('sales.thermal', ['order' => $sale, 'pdfHeight' => $height])
            ->setPaper([0, 0, 216, $height], 'portrait');

        ActivityLogger::log('Sales', 'export', $sale, null, null, 'Thermal receipt printed for sale #' . $sale->order_no);

        return $pdf->stream('thermal-receipt-' . $sale->order_no . '.pdf');
    }

    public function taxInvoice(Order $sale)
    {
        $this->authorize('view sales');

        if (auth()->user()->location_id && !auth()->user()->hasRole('super-admin') && $sale->location_id !== auth()->user()->location_id) {
            abort(403);
        }

        if (($sale->source ?? 'POS') !== 'POS' || !$sale->is_gst) {
            abort(404);
        }

        if (request()->boolean('auto_print') && !request()->boolean('stream')) {
            return view('sales.pdf-print-wrapper', [
                'title' => 'Tax Invoice ' . $sale->order_no,
                'pdfUrl' => route('admin.sales.tax-invoice', [$sale, 'stream' => 1]),
            ]);
        }

        $sale->load(['customer', 'location', 'user', 'customerAddress', 'items.product']);

        $pdf = Pdf::loadView('sales.tax-invoice', ['order' => $sale])
            ->setPaper('a4', 'portrait');

        ActivityLogger::log('Sales', 'export', $sale, null, null, 'Tax Invoice PDF exported for sale #' . $sale->order_no);

        return $pdf->stream('tax-invoice-' . $sale->order_no . '.pdf');
    }

    private function generateAndStoreThermalPdf(Order $sale): string
    {
        $oldOrderNo = $sale->getOriginal('order_no');
        if ($oldOrderNo && $oldOrderNo !== $sale->order_no) {
            $oldFolder = public_path('uploads/invoice/' . str_replace(['/', '\\'], '-', $oldOrderNo));
            if (file_exists($oldFolder)) {
                $oldFiles = glob($oldFolder . '/*');
                if (is_array($oldFiles)) {
                    foreach ($oldFiles as $oldFile) {
                        if (is_file($oldFile)) {
                            @unlink($oldFile);
                        }
                    }
                }
                @rmdir($oldFolder);
            }
        }

        $sale->loadMissing(['customer', 'location', 'customerAddress', 'items.product.subCategory', 'items.product.category']);
        $height = $this->measureThermalHeight($sale);

        $pdf = Pdf::loadView('sales.thermal', ['order' => $sale, 'pdfHeight' => $height])
            ->setPaper([0, 0, 216, $height], 'portrait');

        $safeFolder = str_replace(['/', '\\'], '-', $sale->order_no);
        $folderPath = public_path('uploads/invoice/' . $safeFolder);

        if (!file_exists($folderPath)) {
            mkdir($folderPath, 0777, true);
        } else {
            $files = glob($folderPath . '/*');
            if (is_array($files)) {
                foreach ($files as $file) {
                    if (is_file($file)) {
                        @unlink($file);
                    }
                }
            }
        }

        $fileName = 'Thermal Receipt ' . $safeFolder . '.pdf';
        $fullPath = $folderPath . '/' . $fileName;

        file_put_contents($fullPath, $pdf->output());

        return $fullPath;
    }

    private function measureThermalHeight(Order $sale): int
    {
        $itemCount = $sale->items->count();
        $low = 150;
        $high = 400 + ($itemCount * 40);

        while ($this->thermalPageCount($sale, $high) > 1) {
            $high += 200;
        }

        while ($high - $low > 1) {
            $mid = intdiv($low + $high, 2);
            if ($this->thermalPageCount($sale, $mid) > 1) {
                $low = $mid;
            } else {
                $high = $mid;
            }
        }

        return $high + 4;
    }

    private function thermalPageCount(Order $sale, int $height): int
    {
        $pdf = Pdf::loadView('sales.thermal', ['order' => $sale, 'pdfHeight' => $height])
            ->setPaper([0, 0, 216, $height], 'portrait');
        $pdf->render();

        return $pdf->getDomPDF()->getCanvas()->get_page_count();
    }

    private function measureViewHeight(string $view, array $data, int $itemCount): int
    {
        $low = 150;
        $high = 400 + ($itemCount * 40);

        $pageCount = function (int $height) use ($view, $data) {
            $pdf = Pdf::loadView($view, array_merge($data, ['pdfHeight' => $height]))
                ->setPaper([0, 0, 216, $height], 'portrait');
            $pdf->render();

            return $pdf->getDomPDF()->getCanvas()->get_page_count();
        };

        while ($pageCount($high) > 1) {
            $high += 200;
        }

        while ($high - $low > 1) {
            $mid = intdiv($low + $high, 2);
            if ($pageCount($mid) > 1) {
                $low = $mid;
            } else {
                $high = $mid;
            }
        }

        return $high + 4;
    }

    public function label(Order $sale)
    {
        $this->authorize('view sales');

        if (auth()->user()->location_id && !auth()->user()->hasRole('super-admin') && $sale->location_id !== auth()->user()->location_id) {
            abort(403);
        }

        if (($sale->source ?? 'POS') !== 'ONLINE' && !$sale->is_shipping && (float)$sale->shipping_charge <= 0 && !$sale->customer_address_id) {
            abort(403, 'Shipping label print is only available for online orders or sales with shipping.');
        }

        if (request()->boolean('auto_print') && !request()->boolean('stream')) {
            return view('sales.pdf-print-wrapper', [
                'title' => 'Shipping Label ' . $sale->order_no,
                'pdfUrl' => route('admin.sales.label', [$sale, 'auto_print' => 1, 'stream' => 1]),
            ]);
        }

        $sale->load(['customer', 'location', 'user', 'coupon', 'customerAddress', 'items.product.variants.attributeValue.attribute', 'payment']);

        $height = $this->measureViewHeight('sales.label', ['order' => $sale], $sale->items->count());

        $pdf = Pdf::loadView('sales.label', ['order' => $sale, 'pdfHeight' => $height])
            ->setPaper([0, 0, 216, $height], 'portrait');

        ActivityLogger::log('Sales', 'export', $sale, null, null, 'Shipping label printed for sale #' . $sale->order_no);

        return $pdf->stream('shipping-label-' . $sale->order_no . '.pdf');
    }

    private function autoPrintPdf($pdf, string $filename)
    {
        $dompdf = $pdf->getDomPDF();
        $dompdf->render();

        if (request()->boolean('auto_print')) {
            $dompdf->getCanvas()->javascript('this.print({bUI: true, bSilent: false, bShrinkToFit: true});');
        }

        return response($dompdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $filename . '"',
        ]);
    }

    public function edit(Order $sale)
    {
        $this->authorize('edit sales');

        if (!can_modify_past_date_record($sale->created_at)) {
            return redirect()
                ->route('admin.sales.show', $sale)
                ->with('error', 'You do not have permission to edit past date records.');
        }

        $user = auth()->user();
        $isRestricted = $user->location_id && !$user->hasRole('super-admin');

        if ($isRestricted && $sale->location_id !== $user->location_id) {
            abort(403);
        }

        if (($sale->source ?? 'POS') === 'ONLINE') {
            return redirect()
                ->route('admin.sales.show', $sale)
                ->with('error', 'Online orders cannot be edited from sales.');
        }

        if (!in_array((int) $sale->status, [Order::STATUS_PENDING, Order::STATUS_APPROVE], true)) {
            return redirect()
                ->route('admin.sales.show', $sale)
                ->with('error', 'Only pending or approved sales can be edited.');
        }

        if ($sale->cancellationRequest && $sale->cancellationRequest->status === 'pending') {
            return redirect()
                ->route('admin.sales.show', $sale)
                ->with('error', 'This sale has a pending cancellation request and cannot be edited.');
        }

        $customers = Customer::where('status', 1)
            ->with('addresses')
            ->when($isRestricted, fn($q) => $q->where(fn($sub) => $sub->where('location_id', $user->location_id)->orWhere('id', $sale->customer_id)))
            ->orderBy('name')->get();
        if ($isRestricted) {
            $locations = Location::where('id', $user->location_id)->get();
        } else {
            $locations = Location::where('status', 1)->orderBy('name')->get();
        }
        $sale->load(['items.product.variants.attributeValue.attribute', 'salePayments', 'customer.addresses', 'customerAddress']);
        $defaultLocationId = $isRestricted ? $user->location_id : null;

        $existingItems = $sale->items->map(function ($item) {
            $product = $item->product;
            $multiplier = $this->stockMultiplierFor((int) $item->product_id, $item->pair_type, $item->custom_size_value ? (float) $item->custom_size_value : null);
            $physicalQty = (float) $item->quantity * $multiplier;
            $unitPurchasePrice = $physicalQty > 0 ? round((float) $item->purchase_price / $physicalQty, 2) : (float) $item->purchase_price;

            return [
                'order_item_id' => $item->id,
                'product_id' => $item->product_id,
                'product_variant_id' => $item->product_variant_id,
                'purchase_item_id' => $item->purchase_item_id,
                'purchase_price' => $unitPurchasePrice,
                'total_purchase_price' => (float) $item->purchase_price,
                'pair_type' => $item->pair_type ?? 'single',
                'custom_size_value' => $item->custom_size_value !== null ? (float) $item->custom_size_value : null,
                'price' => $item->price,
                'mrp' => $item->mrp ?? ($item->product?->mrp ?? 0),
                'quantity' => $item->quantity,
                'discount_type' => $item->discount_type ?? 'flat',
                'discount_value' => $item->discount_value ?? 0,
                'product' => $product ? [
                    'id' => $product->id,
                    'name' => $product->name,
                    'barcode' => $product->barcode,
                    'label' => $product->name . ' (' . ($product->barcode ?? '-') . ')',
                    'price' => (float) $product->sale_price,
                    'purchase_price' => (float) $product->purchase_price,
                    'image' => $product->primary_image_url,
                    'type' => $product->type ?? ($product->is_variable ? 'variable' : 'simple'),
                    'pair_product' => (bool) $product->pair_product,
                    'custom_sizes' => $product->custom_sizes ?? [],
                    'variants' => $product->variants->map(fn($v) => [
                        'id' => $v->id,
                        'barcode' => $v->barcode,
                        'attr_name' => $v->attributeValue->attribute->name ?? 'Attribute',
                        'value_name' => $v->attributeValue->value ?? '',
                        'sale_price' => (float) ($v->sale_price ?? $product->sale_price),
                        'purchase_price' => (float) ($v->purchase_price ?? $product->purchase_price),
                        'mrp' => (float) ($v->mrp ?? $product->mrp ?? 0),
                        'custom_sizes' => $v->custom_sizes ?? [],
                    ])->values()->toArray(),
                    'stock_by_location' => $product->getVariantStock() ?: $product->inventories->pluck('quantity', 'location_id')->all(),
                ] : null,
            ];
        })->values();
        $states = State::where('status', State::STATUS_ACTIVE)->orderBy('name')->get();
        return view('sales.edit', ['order' => $sale, 'customers' => $customers, 'locations' => $locations, 'states' => $states, 'existingItems' => $existingItems, 'isRestricted' => $isRestricted, 'defaultLocationId' => $defaultLocationId]);
    }

    public function update(Request $request, Order $sale)
    {
        $this->authorize('edit sales');

        if (!can_modify_past_date_record($sale->created_at)) {
            return response()->json([
                'status' => 'error',
                'message' => 'You do not have permission to edit past date records.',
            ], 403);
        }

        $authUser = auth()->user();
        $isRestricted = $authUser->location_id && !$authUser->hasRole('super-admin');
        if ($isRestricted && (int) $request->location_id !== (int) $authUser->location_id) {
            return response()->json([
                'status' => 'error',
                'message' => 'You can only update sales for your assigned location.',
            ], 403);
        }

        if (($sale->source ?? 'POS') === 'ONLINE') {
            return response()->json(['status' => 'error', 'message' => 'Online orders cannot be edited from sales.'], 422);
        }

        if (!in_array((int) $sale->status, [Order::STATUS_PENDING, Order::STATUS_APPROVE], true)) {
            return response()->json(['status' => 'error', 'message' => 'Only pending or approved sales can be edited.'], 422);
        }

        if ($sale->cancellationRequest && $sale->cancellationRequest->status === 'pending') {
            return response()->json(['status' => 'error', 'message' => 'This sale has a pending cancellation request and cannot be edited.'], 422);
        }

        $validator = Validator::make($request->all(), [
            'location_id' => ['required', 'exists:locations,id'],
            'customer_id' => [
                'required',
                function ($attribute, $value, $fail) {
                    if ($value !== '0' && !\DB::table('customers')->where('id', $value)->exists()) {
                        $fail('The selected customer is invalid.');
                    }
                }
            ],
            'customer_address_id' => ['nullable', 'exists:customer_addresses,id'],
            'paid_cash_amount' => ['required_if:payment_status,2,3', 'nullable', 'numeric', 'min:0'],
            'paid_online_amount' => ['required_if:payment_status,2,3', 'nullable', 'numeric', 'min:0'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.order_item_id' => ['nullable', 'integer'],
            'items.*.purchase_item_id' => ['nullable', 'integer'],
            'items.*.purchase_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.product_id' => ['required', 'exists:products,id'],
            'items.*.product_variant_id' => ['nullable', 'exists:product_variants,id'],
            'items.*.pair_type' => ['nullable', 'string', 'in:single,pair'],
            'items.*.custom_size_value' => ['nullable', 'numeric', 'min:0.01'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.price' => ['required', 'numeric', 'min:0.01'],
            'items.*.discount_type' => ['nullable', 'string', 'in:flat,percentage'],
            'items.*.discount_value' => ['nullable', 'numeric', 'min:0'],
            'discount_type' => ['nullable', 'string', 'in:flat,percentage,MANUAL,COUPON'],
            'discount_value' => ['nullable', 'numeric', 'min:0'],
            'order_discount_type' => ['nullable', 'string', 'in:flat,percentage'],
            'order_discount_value' => ['nullable', 'numeric', 'min:0'],
            'is_shipping' => ['nullable', 'boolean'],
            'shipping_charge' => ['nullable', 'numeric', 'min:0'],
            'status' => ['nullable', 'integer', 'in:1,2'],
            'payment_status' => ['nullable', 'integer', 'in:1,2,3'],
            'source' => ['nullable', 'string', 'in:POS,ONLINE'],
            'coupon_id' => ['nullable', 'exists:coupons,id'],
        ], [], [
            'location_id' => 'location',
            'customer_id' => 'customer',
            'customer_address_id' => 'shipping address',
            'coupon_id'   => 'coupon',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => 'error', 'message' => $validator->errors()], 422);
        }

        if ($request->boolean('is_shipping')) {
            if (empty($request->customer_id) || $request->customer_id === '0') {
                return response()->json([
                    'status' => 'error',
                    'message' => ['customer_id' => ['Shipping cannot be applied to Walk-in customer. Please select a customer.']],
                ], 422);
            }
            $customer = Customer::with('addresses')->find($request->customer_id);
            $selectedAddress = null;
            if ($request->filled('customer_address_id')) {
                $selectedAddress = CustomerAddress::where('customer_id', $request->customer_id)->where('id', $request->customer_address_id)->first();
            }
            if (!$selectedAddress && $customer) {
                $selectedAddress = $customer->addresses()->first();
            }

            if (!$selectedAddress || empty(trim($selectedAddress->address ?? '')) || empty(trim($selectedAddress->state ?? ''))) {
                return response()->json([
                    'status' => 'error',
                    'message' => ['customer_address_id' => ['Customer address and state are mandatory when shipping is enabled. Please update customer details.']],
                ], 422);
            }

            $shippingCharge = (float) $request->input('shipping_charge', 0);
            if ($shippingCharge <= 0) {
                return response()->json([
                    'status' => 'error',
                    'message' => ['shipping_charge' => ['Shipping charge must be greater than 0 when shipping is enabled.']],
                ], 422);
            }
        }

        if ((int) ($request->payment_status ?? 0) === Order::PAYMENT_STATUS_PARTIAL) {
            $paidCash = (float) ($request->paid_cash_amount ?? 0);
            $paidOnline = (float) ($request->paid_online_amount ?? 0);
            if (($paidCash + $paidOnline) <= 0) {
                return response()->json([
                    'status' => 'error',
                    'message' => ['paid_cash_amount' => ['Paid amount must be greater than 0 for Partially Paid status.']],
                ], 422);
            }
        }

        if ($request->customer_id === '0' || $request->customer_id === '') {
            $request->merge(['customer_id' => null]);
        }

        $isApprove = ($request->status ?? 2) == 2;
        $isCancelled = ($request->status ?? 2) == 6;

        $customSizeError = $this->getCustomSizeError($request->items);
        if ($customSizeError) {
            return response()->json([
                'status' => 'error',
                'message' => ['items' => [$customSizeError]],
            ], 422);
        }

        $minPriceError = $this->getMinPriceError(
            $request->items,
            $request->order_discount_type ?? 'flat',
            (float) ($request->order_discount_value ?? 0)
        );
        if ($minPriceError) {
            return response()->json([
                'status' => 'error',
                'message' => ['items' => [$minPriceError]],
            ], 422);
        }
        $wasApproved = ((int) $sale->status === Order::STATUS_APPROVE);
        $oldLocationId = (int) $sale->location_id;
        $oldItemsSnapshot = $sale->items->map(function ($item) {
            return [
                'id'                 => $item->id,
                'product_id'         => $item->product_id,
                'product_variant_id' => $item->product_variant_id,
                'purchase_item_id'   => $item->purchase_item_id,
                'purchase_price'     => (float) $item->purchase_price,
                'pair_type'          => $item->pair_type ?? 'single',
                'custom_size_value'  => $item->custom_size_value ?? null,
                'quantity'           => $item->quantity,
                'price'              => (float) $item->price,
            ];
        })->values();

        if ($isApprove) {
            $stockError = $this->getStockError($request->items, (int) $request->location_id, ($wasApproved && $oldLocationId === (int) $request->location_id) ? $oldItemsSnapshot->all() : []);
            if ($stockError) {
                return response()->json([
                    'status' => 'error',
                    'message' => ['items' => [$stockError]],
                ], 422);
            }
        }

        try {
            DB::transaction(function () use ($request, $isApprove, $isCancelled, $sale, $wasApproved, $oldLocationId, $oldItemsSnapshot) {
                $totalAmount = 0.0;
                $itemsData = [];

                foreach ($request->items as $itemData) {
                    $qty = (int) $itemData['quantity'];
                    $price = (float) $itemData['price'];
                    $mrp = isset($itemData['mrp']) && $itemData['mrp'] !== '' ? (float) $itemData['mrp'] : null;
                    $basePrice = ($mrp !== null && $mrp > 0) ? $mrp : $price;
                    $subtotal = $qty * $basePrice;

                    $discVal = (float) ($itemData['discount_value'] ?? 0);
                    $discType = $itemData['discount_type'] ?? 'flat';

                    $discAmount = 0.0;
                    if ($discType === 'flat') {
                        $discAmount = $discVal;
                    } else if ($discType === 'percentage') {
                        $discAmount = $subtotal * ($discVal / 100);
                    }

                    if ($discAmount > $subtotal) {
                        $discAmount = $subtotal;
                    }

                    $itemTotal = $subtotal - $discAmount;
                    $totalAmount += $itemTotal;

                    $pairType = $itemData['pair_type'] ?? 'single';
                    $customSizeVal = (isset($itemData['custom_size_value']) && $itemData['custom_size_value'] !== '') ? (float) $itemData['custom_size_value'] : null;
                    $physicalQty = ($customSizeVal !== null && $customSizeVal > 0) ? ($qty * $customSizeVal) : ($pairType === 'pair' ? ($qty * 2.0) : (float) $qty);

                    // Check if this item already existed in the database for this sale
                    $orderItemId = !empty($itemData['order_item_id']) ? (int) $itemData['order_item_id'] : null;
                    $existingItem = null;
                    if ($orderItemId) {
                        $existingItem = $oldItemsSnapshot->firstWhere('id', $orderItemId);
                    }
                    if (!$existingItem) {
                        $existingItem = $oldItemsSnapshot->first(function ($old) use ($itemData) {
                            return (int)$old['product_id'] === (int)$itemData['product_id']
                                && ((empty($old['product_variant_id']) && empty($itemData['product_variant_id'])) || (int)($old['product_variant_id'] ?? 0) === (int)($itemData['product_variant_id'] ?? 0));
                        });
                    }

                    if ($existingItem && (float)($existingItem['purchase_price'] ?? 0) > 0) {
                        // PRESERVE the exact database purchase price for this existing sale item
                        $origMultiplier = $this->stockMultiplierFor((int)$existingItem['product_id'], $existingItem['pair_type'], $existingItem['custom_size_value'] ? (float)$existingItem['custom_size_value'] : null);
                        $origPhysicalQty = (float)$existingItem['quantity'] * $origMultiplier;
                        $origUnitCost = $origPhysicalQty > 0 ? ((float)$existingItem['purchase_price'] / $origPhysicalQty) : (float)$existingItem['purchase_price'];

                        $purchasePrice = round($origUnitCost * $physicalQty, 2);
                        $purchaseItemId = $existingItem['purchase_item_id'] ?? null;
                    } else {
                        // Newly added item during sale edit
                        $purchaseItemId = !empty($itemData['purchase_item_id']) ? (int) $itemData['purchase_item_id'] : null;
                        $unitPurchasePrice = (isset($itemData['purchase_price']) && is_numeric($itemData['purchase_price']) && (float)$itemData['purchase_price'] > 0)
                            ? (float) $itemData['purchase_price']
                            : ($purchaseItemId ? (float) (PurchaseItem::where('id', $purchaseItemId)->value('purchase_price') ?? PurchaseBillItem::where('id', $purchaseItemId)->value('purchase_price')) : null);

                        $batchAlloc = PurchaseBatchService::calculateTotalCostPrice(
                            (int) $itemData['product_id'],
                            !empty($itemData['product_variant_id']) ? (int) $itemData['product_variant_id'] : null,
                            (int) $request->location_id,
                            $physicalQty,
                            $purchaseItemId,
                            $unitPurchasePrice,
                            (int) $sale->id
                        );

                        $productObj = Product::find($itemData['product_id']);
                        $purchasePrice = $batchAlloc['total_cost'];
                        if ($purchasePrice <= 0 && $unitPurchasePrice > 0) {
                            $purchasePrice = (float) $unitPurchasePrice;
                        }

                        if ($productObj && $productObj->pair_product && !empty($productObj->custom_sizes)) {
                            $maxSize = (float) (collect($productObj->custom_sizes)->pluck('size')->map(fn($s) => (float)$s)->max() ?: 1.0);
                            if ($maxSize > 0) {
                                $soldSize = ($customSizeVal !== null && $customSizeVal > 0) ? $customSizeVal : 2.0;
                                $purchasePrice = round(($purchasePrice / $maxSize) * $soldSize * $qty, 2);
                            } else {
                                $purchasePrice = round($purchasePrice * $qty, 2);
                            }
                        } else {
                            $purchasePrice = round($purchasePrice * $qty, 2);
                        }
                        $purchaseItemId = $batchAlloc['primary_purchase_item_id'];
                    }

                    $itemsData[] = [
                        'product_id' => $itemData['product_id'],
                        'product_variant_id' => $itemData['product_variant_id'] ?? null,
                        'purchase_item_id' => $purchaseItemId,
                        'purchase_price' => $purchasePrice,
                        'pair_type' => $itemData['pair_type'] ?? 'single',
                        'custom_size_value' => (isset($itemData['custom_size_value']) && $itemData['custom_size_value'] !== '') ? (float) $itemData['custom_size_value'] : null,
                        'mrp' => $mrp,
                        'quantity' => $qty,
                        'price' => $price,
                        'discount_type' => $discType,
                        'discount_value' => $discVal,
                        'discount_amount' => $discAmount,
                        'total' => $itemTotal,
                    ];
                }

                // Compare old items vs new items to detect if items actually changed
                $oldItems = $sale->items()->get();
                $itemsChanged = false;
                if ($oldItems->count() !== count($itemsData)) {
                    $itemsChanged = true;
                } else {
                    $oldNorm = $oldItems->map(fn($item) => [
                        'product_id'         => (int) $item->product_id,
                        'product_variant_id' => $item->product_variant_id ? (int) $item->product_variant_id : null,
                        'pair_type'          => $item->pair_type ?? 'single',
                        'custom_size_value'  => $item->custom_size_value !== null ? round((float) $item->custom_size_value, 3) : null,
                        'quantity'           => (int) $item->quantity,
                        'price'              => round((float) $item->price, 2),
                        'discount_type'      => $item->discount_type ?? 'flat',
                        'discount_value'     => round((float) ($item->discount_value ?? 0), 2),
                        'total'              => round((float) $item->total, 2),
                    ])->sortBy(['product_id', 'product_variant_id', 'price', 'quantity'])->values()->all();

                    $newNorm = collect($itemsData)->map(fn($item) => [
                        'product_id'         => (int) $item['product_id'],
                        'product_variant_id' => !empty($item['product_variant_id']) ? (int) $item['product_variant_id'] : null,
                        'pair_type'          => $item['pair_type'] ?? 'single',
                        'custom_size_value'  => (isset($item['custom_size_value']) && $item['custom_size_value'] !== '') ? round((float) $item['custom_size_value'], 3) : null,
                        'quantity'           => (int) $item['quantity'],
                        'price'              => round((float) $item['price'], 2),
                        'discount_type'      => $item['discount_type'] ?? 'flat',
                        'discount_value'     => round((float) ($item['discount_value'] ?? 0), 2),
                        'total'              => round((float) $item['total'], 2),
                    ])->sortBy(['product_id', 'product_variant_id', 'price', 'quantity'])->values()->all();

                    if ($oldNorm != $newNorm) {
                        $itemsChanged = true;
                    }
                }

                $locationChanged = ((int) $sale->location_id !== (int) $request->location_id);

                // Sale was already approved (stock deducted) — only restore it if items, location, or status changed
                if ($wasApproved && ($itemsChanged || $locationChanged || !$isApprove)) {
                    foreach ($oldItemsSnapshot as $old) {
                        $multiplier = $this->stockMultiplierFor((int) $old['product_id'], $old['pair_type'], $old['custom_size_value'] ? (float) $old['custom_size_value'] : null);
                        $stockRestore = (int) round($old['quantity'] * $multiplier);
                        $this->logInventoryChange((int) $old['product_id'], $oldLocationId, $stockRestore, 'Stock restored for edited sale #' . $sale->order_no);
                        $oldUnitPrice = $stockRestore > 0 ? ((float)($old['purchase_price'] ?? 0) / $stockRestore) : (float)($old['purchase_price'] ?? 0);
                        PurchaseBatchService::addBatchStock($oldLocationId, (int)$old['product_id'], !empty($old['product_variant_id']) ? (int)$old['product_variant_id'] : null, $old['purchase_item_id'] ?? null, $oldUnitPrice, (float)$stockRestore);
                    }
                }

                $discVal = (float) ($request->order_discount_value ?? 0);
                $discType = $discVal > 0 ? ($request->order_discount_type ?? 'flat') : null;

                $orderDiscountAmount = 0.0;
                if ($discVal > 0) {
                    if ($discType === 'flat') {
                        $orderDiscountAmount = $discVal;
                    } else if ($discType === 'percentage') {
                        $orderDiscountAmount = $totalAmount * ($discVal / 100);
                    }
                }

                if ($orderDiscountAmount > $totalAmount) {
                    $orderDiscountAmount = $totalAmount;
                }

                $finalAmount = $totalAmount - $orderDiscountAmount;

                $source = $request->input('source', $sale->source ?? 'POS');
                $isGst = $request->boolean('is_gst');
                if ($source === 'ONLINE') {
                    $isGst = false;
                }
                $taxAmount = 0.0;
                $orderPrefix = 'SA';

                if ($isGst) {
                    $orderPrefix = 'GS';
                    $gstRate = (float) Setting::getValue('purchase_gst_rate', 3);
                    $halfRate = $gstRate / 2;
                    $cgst = round($finalAmount * ($halfRate / 100), 2);
                    $sgst = round($finalAmount * ($halfRate / 100), 2);
                    $taxAmount = $cgst + $sgst;
                }

                $isShipping = $request->boolean('is_shipping');
                $shippingCharge = 0.0;
                $resolvedAddressId = null;
                if ($isShipping) {
                    if ($request->customer_id) {
                        $customerObj = Customer::with('addresses')->find($request->customer_id);
                        $selectedAddress = null;
                        if ($request->filled('customer_address_id')) {
                            $selectedAddress = CustomerAddress::where('customer_id', $request->customer_id)->where('id', $request->customer_address_id)->first();
                        }
                        if (!$selectedAddress && $customerObj) {
                            $selectedAddress = $customerObj->addresses()->first();
                        }

                        if ($selectedAddress) {
                            $resolvedAddressId = $selectedAddress->id;
                        }
                    }
                    $shippingCharge = max(0, (float) $request->input('shipping_charge', 0));
                }

                $grandTotal = round($finalAmount + $taxAmount + $shippingCharge);

                $resolvedPaymentStatus = $isCancelled ? Order::PAYMENT_STATUS_PENDING : ($request->payment_status ?? $sale->payment_status ?? 1);

                $alreadyDebitedForThisSale = 0.0;
                if ((int) $sale->customer_id === (int) $request->customer_id
                    && in_array((int) $sale->payment_status, [Order::PAYMENT_STATUS_PAID, Order::PAYMENT_STATUS_PARTIAL], true)
                ) {
                    $alreadyDebitedForThisSale = (float) $sale->paid_cash_amount + (float) $sale->paid_online_amount;
                }

                $useCreditBalance = $request->boolean('use_credit_balance', false);

                [$resolvedPaymentStatus, $cappedCashInput, $cappedOnlineInput] = $this->capPaymentToCustomerBalance(
                    $request->customer_id,
                    (int) $resolvedPaymentStatus,
                    $grandTotal,
                    (float) ($request->paid_cash_amount ?? 0),
                    (float) ($request->paid_online_amount ?? 0),
                    $alreadyDebitedForThisSale,
                    $useCreditBalance
                );

                [$paymentMethod, $paidCash, $paidOnline] = $this->resolvePaymentSplit(
                    $resolvedPaymentStatus,
                    $grandTotal,
                    $cappedCashInput,
                    $cappedOnlineInput
                );

                $updateData = [
                    'customer_id' => $request->customer_id,
                    'customer_address_id' => $resolvedAddressId,
                    'location_id' => $request->location_id,
                    'use_credit_balance' => $useCreditBalance,
                    'payment_method' => $paymentMethod,
                    'paid_cash_amount' => $paidCash,
                    'paid_online_amount' => $paidOnline,
                    'status' => $request->status ?? 2,
                    'payment_status' => $resolvedPaymentStatus,
                    'is_gst' => $isGst,
                    'tax_amount' => $taxAmount,
                    'is_shipping' => $isShipping,
                    'shipping_charge' => $shippingCharge,
                    'final_amount' => $grandTotal,
                    'source' => $source,
                    'order_discount_type' => $discType,
                    'order_discount_value' => $discVal,
                    'coupon_id' => $request->has('coupon_id') ? $request->coupon_id : $sale->coupon_id,
                ];

                if ($isCancelled && $request->filled('cancellation_reason')) {
                    $updateData['cancellation_reason'] = $request->cancellation_reason;
                }

                if ($sale->is_gst !== $isGst) {
                    $updateData['order_no'] = generate_invoice_no($orderPrefix, Order::class, 'order_no');
                }

                if ($request->filled('order_date') && (auth()->user()->hasRole('super-admin') || auth()->user()->can('edit past date records'))) {
                    $timeStr = $sale->created_at ? $sale->created_at->format('H:i:s') : now()->format('H:i:s');
                    try {
                        $orderDate = Carbon::createFromFormat('d-m-Y H:i:s', trim($request->order_date) . ' ' . $timeStr);
                    } catch (\Throwable $e) {
                        $orderDate = Carbon::parse(trim($request->order_date) . ' ' . $timeStr);
                    }
                    $updateData['created_at'] = $orderDate;
                }

                $oldFieldsSnapshot = $sale->only(array_keys($updateData));

                Order::withoutActivityLogging(fn() => $sale->update($updateData));

                if (isset($orderDate)) {
                    DB::table('orders')->where('id', $sale->id)->update(['created_at' => $orderDate->toDateTimeString()]);
                }

                // Check if payment details changed
                $paymentChanged = ((int) $sale->getOriginal('payment_status') !== (int) $resolvedPaymentStatus)
                    || (abs((float) $sale->getOriginal('paid_cash_amount') - (float) $paidCash) >= 0.01)
                    || (abs((float) $sale->getOriginal('paid_online_amount') - (float) $paidOnline) >= 0.01)
                    || ($sale->getOriginal('payment_method') !== $paymentMethod)
                    || isset($orderDate);

                if ($paymentChanged) {
                    if ($resolvedPaymentStatus === Order::PAYMENT_STATUS_PENDING) {
                        SalePayment::where('order_id', $sale->id)->delete();
                        $sale->payments()->delete();
                    } else {
                        $editPaidTotal = $paidCash + $paidOnline;
                        if ($editPaidTotal > 0) {
                            SalePayment::where('order_id', $sale->id)->delete();
                            $sale->payments()->delete();
                            $sp = SalePayment::create([
                                'order_id'       => $sale->id,
                                'location_id'    => $sale->location_id,
                                'amount'         => $editPaidTotal,
                                'cash_amount'    => $paidCash,
                                'online_amount'  => $paidOnline,
                                'payment_method' => $paymentMethod,
                                'created_by'     => auth()->id(),
                            ]);
                            if (isset($orderDate)) {
                                DB::table('sale_payments')->where('id', $sp->id)->update(['created_at' => $orderDate->toDateTimeString()]);
                            }
                        }
                    }
                }

                if ($itemsChanged) {
                    $sale->items()->delete();

                    foreach ($itemsData as $item) {
                        OrderItem::create([
                            'order_id' => $sale->id,
                            'product_id' => $item['product_id'],
                            'product_variant_id' => $item['product_variant_id'],
                            'purchase_item_id' => $item['purchase_item_id'],
                            'purchase_price' => $item['purchase_price'],
                            'pair_type' => $item['pair_type'],
                            'custom_size_value' => $item['custom_size_value'],
                            'mrp' => $item['mrp'],
                            'quantity' => $item['quantity'],
                            'price' => $item['price'],
                            'discount_type' => $item['discount_type'],
                            'discount_value' => $item['discount_value'],
                            'discount_amount' => $item['discount_amount'],
                            'total' => $item['total'],
                        ]);

                        if ($isApprove) {
                            $stockDeduct = (int) round($item['quantity'] * $this->stockMultiplierFor((int) $item['product_id'], $item['pair_type'], $item['custom_size_value']));
                            $this->logInventoryChange((int) $item['product_id'], (int) $request->location_id, -$stockDeduct, 'Stock deducted for updated sale #' . $sale->order_no);
                            $unitPrice = $stockDeduct > 0 ? ((float)$item['purchase_price'] / $stockDeduct) : (float)$item['purchase_price'];
                            PurchaseBatchService::deductBatchStock((int)$request->location_id, (int)$item['product_id'], !empty($item['product_variant_id']) ? (int)$item['product_variant_id'] : null, $unitPrice, (float)$stockDeduct);
                        }
                    }
                } elseif (!$wasApproved && $isApprove) {
                    foreach ($sale->items as $item) {
                        $stockDeduct = (int) round($item->quantity * $this->stockMultiplierFor((int) $item->product_id, $item->pair_type, $item->custom_size_value));
                        $this->logInventoryChange((int) $item->product_id, (int) $request->location_id, -$stockDeduct, 'Stock deducted for updated sale #' . $sale->order_no);
                        $unitPrice = $stockDeduct > 0 ? ((float)$item->purchase_price / $stockDeduct) : (float)$item->purchase_price;
                        PurchaseBatchService::deductBatchStock((int)$request->location_id, (int)$item->product_id, !empty($item->product_variant_id) ? (int)$item->product_variant_id : null, $unitPrice, (float)$stockDeduct);
                    }
                }

                $newItemsSnapshot = collect($itemsData)->map(function ($item) {
                    return [
                        'product_id' => $item['product_id'],
                        'product_variant_id' => $item['product_variant_id'],
                        'quantity' => $item['quantity'],
                        'price' => (float) $item['price'],
                    ];
                })->values()->all();

                $fieldsDiff = array_udiff_assoc($updateData, $oldFieldsSnapshot, function ($a, $b) {
                    if (is_numeric($a) && is_numeric($b)) {
                        return abs((float)$a - (float)$b) < 0.001 ? 0 : 1;
                    }
                    return (string)$a === (string)$b ? 0 : 1;
                });

                if ($itemsChanged || !empty($fieldsDiff)) {
                    ActivityLogger::log(
                        'Sales',
                        'update',
                        $sale,
                        ['fields' => $oldFieldsSnapshot, 'items' => $oldItemsSnapshot],
                        ['fields' => $updateData, 'items' => $newItemsSnapshot],
                        'Order #' . $sale->order_no . ' updated'
                    );
                }
            });
        } catch (\RuntimeException $e) {
            return response()->json([
                'status' => 'error',
                'message' => ['items' => [$e->getMessage()]],
            ], 422);
        }

        if ($request->boolean('send_whatsapp') || $request->input('send_whatsapp') == '1') {
            $pdfPath = $this->generateAndStoreThermalPdf($sale);
            app(WhatsAppCloudService::class)->sendSalesInvoice($sale, $pdfPath);
        }

        return response()->json(['status' => 'success', 'message' => 'Sale updated successfully.', 'id' => $sale->id]);
    }

    public function updateStatus(Request $request, Order $sale)
    {
        if ($request->filled('status') || !$request->filled('payment_status')) {
            if (!can_modify_past_date_record($sale->created_at)) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'You do not have permission to edit past date records.',
                ], 403);
            }
        }

        if ($request->filled('status')) {
            $this->authorize('edit sales status');
        }
        if ($request->filled('payment_status')) {
            $this->authorize('edit sales payment status');
        }
        if (!$request->filled('status') && !$request->filled('payment_status')) {
            $this->authorize('edit sales');
        }

        $validator = Validator::make($request->all(), [
            'status' => ['nullable', 'integer', 'in:1,2,3,4,5,6'],
            'payment_status' => ['nullable', 'integer', 'in:1,2,3'],
            'paid_cash_amount' => ['required_if:payment_status,2,3', 'nullable', 'numeric', 'min:0'],
            'paid_online_amount' => ['required_if:payment_status,2,3', 'nullable', 'numeric', 'min:0'],
            'cancellation_reason' => ['nullable', 'string', 'max:500'],
            'shipped_client_url' => ['required_if:status,3', 'nullable', 'string', 'max:255'],
            'tracking_id' => ['required_if:status,3', 'nullable', 'string', 'max:100'],
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => 'error', 'message' => $validator->errors()], 422);
        }

        $preStatus = (int) $sale->status;
        $prePaymentStatus = (int) $sale->payment_status;

        try {
            DB::transaction(function () use ($request, $sale) {
                if ($request->filled('status')) {
                    $newStatus = (int) $request->status;
                    $oldStatus = (int) $sale->status;

                    if ($newStatus != $oldStatus) {
                        // 1. Terminal status validation
                        if ($oldStatus == Order::STATUS_DELIVERED) {
                            throw new \Exception('Delivered orders cannot be modified.');
                        }
                        if ($oldStatus == Order::STATUS_CANCELLED) {
                            throw new \Exception('Cancelled orders cannot be modified.');
                        }

                        // 2. Backward progression validation (Decline is always allowed from any non-terminal status)
                        if ($newStatus !== Order::STATUS_CANCELLED) {
                            if ($oldStatus == Order::STATUS_APPROVE && $newStatus == Order::STATUS_PENDING) {
                                throw new \Exception('Cannot change status back to Pending once approved.');
                            }
                            if ($oldStatus == Order::STATUS_SHIPPED && in_array($newStatus, [Order::STATUS_PENDING, Order::STATUS_APPROVE])) {
                                throw new \Exception('Cannot change status back once shipped.');
                            }
                            if ($oldStatus == Order::STATUS_OUT_FOR_DELIVERY && in_array($newStatus, [Order::STATUS_PENDING, Order::STATUS_APPROVE, Order::STATUS_SHIPPED])) {
                                throw new \Exception('Cannot change status back once out for delivery.');
                            }
                        }

                        // 3. Step-by-step transition validation
                        if ($newStatus !== Order::STATUS_CANCELLED) {
                            // POS Order checks
                            if (($sale->source ?? 'POS') !== 'ONLINE') {
                                if (!in_array($newStatus, [Order::STATUS_PENDING, Order::STATUS_APPROVE])) {
                                    throw new \Exception('POS orders can only be Pending or Approved.');
                                }
                                if ($oldStatus == Order::STATUS_PENDING && $newStatus != Order::STATUS_APPROVE) {
                                    throw new \Exception('POS orders can only be updated from Pending to Approved.');
                                }
                            } else {
                                // ONLINE Order sequential check (allowing only one-step forward progression)
                                if ($oldStatus == Order::STATUS_PENDING && $newStatus != Order::STATUS_APPROVE) {
                                    throw new \Exception('Pending orders can only be updated to Approved.');
                                }
                                if ($oldStatus == Order::STATUS_APPROVE && $newStatus != Order::STATUS_SHIPPED) {
                                    throw new \Exception('Approved orders can only be updated to Shipped.');
                                }
                                if ($oldStatus == Order::STATUS_SHIPPED && $newStatus != Order::STATUS_OUT_FOR_DELIVERY) {
                                    throw new \Exception('Shipped orders can only be updated to Out for delivery.');
                                }
                                if ($oldStatus == Order::STATUS_OUT_FOR_DELIVERY && $newStatus != Order::STATUS_DELIVERED) {
                                    throw new \Exception('Out for delivery orders can only be updated to Delivered.');
                                }
                            }
                        }

                        // Require cancellation reason when cancelling
                        if ($newStatus == Order::STATUS_CANCELLED && empty($request->cancellation_reason)) {
                            throw new \Exception('Please provide a cancellation reason.');
                        }

                        $deductedGroup = [2, 3, 4, 5];
                        $restoredGroup = [1, 6];

                        $oldInDeducted = in_array($oldStatus, $deductedGroup);
                        $newInDeducted = in_array($newStatus, $deductedGroup);

                        // Transition from Restored to Deducted group: deduct stock
                        if (!$oldInDeducted && $newInDeducted) {
                            $stockError = $this->getStockError($sale->items, (int) $sale->location_id);
                            if ($stockError) {
                                throw new \Exception($stockError);
                            }

                            // Deduct stock
                            foreach ($sale->items as $item) {
                                $stockDeduct = (int) round($item->quantity * $this->stockMultiplierFor((int) $item->product_id, $item->pair_type, $item->custom_size_value));
                                $this->logInventoryChange((int) $item->product_id, (int) $sale->location_id, -$stockDeduct, 'Stock deducted for sale #' . $sale->order_no . ' status change');
                                $unitPrice = $stockDeduct > 0 ? ((float)$item->purchase_price / $stockDeduct) : (float)$item->purchase_price;
                                PurchaseBatchService::deductBatchStock((int)$sale->location_id, (int)$item->product_id, !empty($item->product_variant_id) ? (int)$item->product_variant_id : null, $unitPrice, (float)$stockDeduct);
                            }
                        }
                        // Transition from Deducted to Restored group: restore stock
                        elseif ($oldInDeducted && !$newInDeducted) {
                            // Restore stock
                            foreach ($sale->items as $item) {
                                $stockRestore = (int) round($item->quantity * $this->stockMultiplierFor((int) $item->product_id, $item->pair_type, $item->custom_size_value));
                                $this->logInventoryChange((int) $item->product_id, (int) $sale->location_id, $stockRestore, 'Stock restored for sale #' . $sale->order_no . ' status change');
                                $unitPrice = $stockRestore > 0 ? ((float)$item->purchase_price / $stockRestore) : (float)$item->purchase_price;
                                PurchaseBatchService::addBatchStock((int)$sale->location_id, (int)$item->product_id, !empty($item->product_variant_id) ? (int)$item->product_variant_id : null, $item->purchase_item_id, $unitPrice, (float)$stockRestore);
                            }
                        }

                        $updateData = ['status' => $newStatus];
                        if ($newStatus == Order::STATUS_CANCELLED) {
                            $updateData['cancellation_reason'] = $request->cancellation_reason;

                            // Process Refund for Direct Admin Cancellation
                            $refundAmount = (float) $sale->final_amount;
                            $shippingDeducted = 0.0;
                            $shippedOrLater = in_array((int) $sale->status, [Order::STATUS_SHIPPED, Order::STATUS_OUT_FOR_DELIVERY, Order::STATUS_DELIVERED], true);

                            if ($shippedOrLater) {
                                $address = CustomerAddress::find($sale->customer_address_id);
                                if ($address && $address->state) {
                                    $state = State::where('name', $address->state)->first();
                                    if ($state) {
                                        $shippingDeducted = (float) $state->shipping_charge;
                                    }
                                }
                                $refundAmount = max(0.0, $refundAmount - $shippingDeducted);
                            }

                            $refundGatewayId = null;

                            // Trigger Razorpay refund if paid online and payment is captured
                            $payment = $sale->payment;
                            if ($payment && $payment->gateway === 'razorpay' && !empty($payment->gateway_payment_id) && $payment->status === OrderPayment::STATUS_CAPTURED) {
                                $paymentMode = Setting::getValue('razorpay_payment_mode', 'test');
                                $razorpayKeyId = Setting::getValue($paymentMode === 'live' ? 'razorpay_live_key_id' : 'razorpay_test_key_id', '');
                                $razorpayKeySecret = Setting::getValue($paymentMode === 'live' ? 'razorpay_live_key_secret' : 'razorpay_test_key_secret', '');

                                if (empty($razorpayKeyId) || empty($razorpayKeySecret)) {
                                    throw new \Exception('Razorpay credentials are not configured.');
                                }

                                $refundAmountInPaise = round($refundAmount * 100);

                                if ($refundAmountInPaise > 0) {
                                    $response = Http::withBasicAuth($razorpayKeyId, $razorpayKeySecret)
                                        ->post("https://api.razorpay.com/v1/payments/{$payment->gateway_payment_id}/refund", [
                                            'amount' => $refundAmountInPaise,
                                            'speed' => 'normal',
                                        ]);

                                    if ($response->failed()) {
                                        Log::error('Razorpay Refund API Failed from Admin updateStatus: ' . $response->body());
                                        throw new \Exception('Razorpay Refund failed: ' . ($response->json('error.description') ?? 'Unknown error'));
                                    }

                                    $refundData = $response->json();
                                    $refundGatewayId = $refundData['id'] ?? null;
                                }

                                // Update payment record to refunded
                                $payment->update([
                                    'status' => OrderPayment::STATUS_REFUNDED
                                ]);

                                // Create a new refunded transaction entry
                                OrderPayment::create([
                                    'order_id' => $sale->id,
                                    'gateway' => 'razorpay',
                                    'gateway_order_id' => $payment->gateway_order_id,
                                    'gateway_payment_id' => $payment->gateway_payment_id,
                                    'status' => OrderPayment::STATUS_REFUNDED,
                                    'amount' => -$refundAmount,
                                    'currency' => $payment->currency ?? 'INR',
                                ]);
                            }

                            // Create or update cancellation request record
                            $cancellationRequest = OrderCancellationRequest::where('order_id', $sale->id)->first();
                            if ($cancellationRequest) {
                                $cancellationRequest->update([
                                    'status' => OrderCancellationRequest::STATUS_APPROVED,
                                    'cancellation_reason' => $request->cancellation_reason ?? $cancellationRequest->cancellation_reason,
                                    'refund_amount' => $refundAmount,
                                    'refund_gateway_id' => $refundGatewayId,
                                ]);
                            } else {
                                OrderCancellationRequest::create([
                                    'order_id' => $sale->id,
                                    'customer_id' => $sale->customer_id,
                                    'cancellation_reason' => $request->cancellation_reason ?? 'Cancelled by Admin',
                                    'status' => OrderCancellationRequest::STATUS_APPROVED,
                                    'refund_amount' => $refundAmount,
                                    'refund_gateway_id' => $refundGatewayId,
                                ]);
                            }
                        }

                        // Record dates for status change
                        if ($newStatus == Order::STATUS_APPROVE) {
                            $updateData['confirmed_at'] = now();
                        } elseif ($newStatus == Order::STATUS_SHIPPED) {
                            $updateData['shipped_at'] = now();
                            $updateData['shipped_client_url'] = $request->shipped_client_url;
                            $updateData['tracking_id'] = $request->tracking_id;
                        } elseif ($newStatus == Order::STATUS_OUT_FOR_DELIVERY) {
                            $updateData['out_for_delivery_at'] = now();
                        } elseif ($newStatus == Order::STATUS_DELIVERED) {
                            $updateData['delivered_at'] = now();
                        }

                        Order::withoutActivityLogging(fn() => $sale->update($updateData));

                        if ($sale->customer && $sale->customer->email) {
                            try {
                                Mail::to($sale->customer->email)->send(new OrderStatusMail($sale));
                            } catch (\Exception $mailEx) {
                                Log::error('Failed to send status mail: ' . $mailEx->getMessage());
                            }
                        }
                    }
                }

                if ($request->filled('payment_status')) {
                    $newStatus = (int) $request->payment_status;
                    $prevPaid = (float) ($sale->paid_cash_amount + $sale->paid_online_amount);
                    $grandTotal = (float) $sale->final_amount;
                    $balanceDue = round(max(0, $grandTotal - $prevPaid), 2);

                    if ($newStatus === Order::PAYMENT_STATUS_PAID) {
                        $cashThis = (float) ($request->paid_cash_amount ?? 0);
                        $onlineThis = (float) ($request->paid_online_amount ?? 0);

                        if ($balanceDue > 0 && round($cashThis + $onlineThis, 2) <= 0) {
                            $cashThis = $balanceDue;
                            $onlineThis = 0;
                        }

                        $targetCashTotal = (float) $sale->paid_cash_amount + $cashThis;
                        $targetOnlineTotal = (float) $sale->paid_online_amount + $onlineThis;

                        [$cappedStatus, $cappedCashTotal, $cappedOnlineTotal] = $this->capPaymentToCustomerBalance(
                            $sale->customer_id,
                            Order::PAYMENT_STATUS_PAID,
                            $grandTotal,
                            $targetCashTotal,
                            $targetOnlineTotal,
                            $prevPaid
                        );

                        $newPaidTotal = round($cappedCashTotal + $cappedOnlineTotal, 2);
                        $installmentAmount = round($newPaidTotal - $prevPaid, 2);

                        if ($installmentAmount > 0) {
                            $installmentOnline = round(max(0, $cappedOnlineTotal - $sale->paid_online_amount), 2);
                            $installmentCash = round($installmentAmount - $installmentOnline, 2);
                            $pmThis = ($installmentCash > 0 && $installmentOnline > 0) ? 'online_cash' : ($installmentOnline > 0 ? 'online' : 'cash');
                            SalePayment::create([
                                'order_id'       => $sale->id,
                                'location_id'    => $sale->location_id,
                                'amount'         => $installmentAmount,
                                'cash_amount'    => $installmentCash,
                                'online_amount'  => $installmentOnline,
                                'payment_method' => $pmThis,
                                'created_by'     => auth()->id(),
                            ]);
                        }

                        [$paymentMethod, $paidCash, $paidOnline] = $this->resolvePaymentSplit(
                            $cappedStatus,
                            $grandTotal,
                            $cappedCashTotal,
                            $cappedOnlineTotal
                        );
                        Order::withoutActivityLogging(fn() => $sale->update([
                            'payment_status'   => $cappedStatus,
                            'payment_method'   => $paymentMethod,
                            'paid_cash_amount' => $paidCash,
                            'paid_online_amount' => $paidOnline,
                        ]));
                    } elseif ($newStatus === Order::PAYMENT_STATUS_PARTIAL) {
                        $newCash = (float) ($request->paid_cash_amount ?? 0);
                        $newOnline = (float) ($request->paid_online_amount ?? 0);
                        $amountThisTime = round($newCash + $newOnline, 2);

                        if ($amountThisTime > $balanceDue + 0.01) {
                            throw new \Exception('Paid amount cannot be greater than the remaining balance due (' . format_price($balanceDue) . ').');
                        }

                        $targetCashTotal = round((float) $sale->paid_cash_amount + $newCash, 2);
                        $targetOnlineTotal = round((float) $sale->paid_online_amount + $newOnline, 2);

                        if ($amountThisTime > 0) {
                            $pmThis = ($newCash > 0 && $newOnline > 0) ? 'online_cash' : ($newOnline > 0 ? 'online' : 'cash');
                            SalePayment::create([
                                'order_id'       => $sale->id,
                                'location_id'    => $sale->location_id,
                                'amount'         => $amountThisTime,
                                'cash_amount'    => $newCash,
                                'online_amount'  => $newOnline,
                                'payment_method' => $pmThis,
                                'created_by'     => auth()->id(),
                            ]);
                        }

                        $intendedStatus = (round($targetCashTotal + $targetOnlineTotal, 2) >= (round($grandTotal, 2) - 0.01))
                            ? Order::PAYMENT_STATUS_PAID
                            : Order::PAYMENT_STATUS_PARTIAL;

                        [$cappedStatus, $cappedCashTotal, $cappedOnlineTotal] = $this->capPaymentToCustomerBalance(
                            $sale->customer_id,
                            $intendedStatus,
                            $grandTotal,
                            $targetCashTotal,
                            $targetOnlineTotal,
                            $prevPaid
                        );

                        [$paymentMethod, $paidCash, $paidOnline] = $this->resolvePaymentSplit(
                            $cappedStatus,
                            $grandTotal,
                            $cappedCashTotal,
                            $cappedOnlineTotal
                        );

                        Order::withoutActivityLogging(fn() => $sale->update([
                            'payment_status'   => $cappedStatus,
                            'payment_method'   => $paymentMethod,
                            'paid_cash_amount' => $paidCash,
                            'paid_online_amount' => $paidOnline,
                        ]));
                    } else {
                        SalePayment::where('order_id', $sale->id)->delete();
                        $sale->payments()->delete();
                        Order::withoutActivityLogging(fn() => $sale->update([
                            'payment_status'   => Order::PAYMENT_STATUS_PENDING,
                            'paid_cash_amount' => 0,
                            'paid_online_amount' => 0,
                            'payment_method'   => null,
                        ]));
                    }
                }
            });
        } catch (\Exception $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 422);
        }

        $logOld = [];
        $logNew = [];
        if ((int) $sale->status !== $preStatus) {
            $logOld['status'] = $preStatus;
            $logNew['status'] = (int) $sale->status;
        }
        if ((int) $sale->payment_status !== $prePaymentStatus) {
            $logOld['payment_status'] = $prePaymentStatus;
            $logNew['payment_status'] = (int) $sale->payment_status;
        }
        if (!empty($logNew)) {
            ActivityLogger::log('Sales', 'update', $sale, $logOld, $logNew, 'Sale #' . $sale->order_no . ' status updated');
        }

        $pendingCount = Order::where('status', 1)->count();

        $statusMessage = 'Sale status updated successfully.';
        if ($request->filled('payment_status') && !$request->filled('status')) {
            $statusMessage = 'Sale payment status updated successfully.';
        }

        return response()->json([
            'status' => 'success',
            'message' => $statusMessage,
            'pending_count' => $pendingCount
        ]);
    }

    private function capPaymentToCustomerBalance(?int $customerId, int $requestedStatus, float $grandTotal, float $cashInput, float $onlineInput, float $alreadyDebitedForThisSale = 0.0, bool $useCreditBalance = true): array
    {
        if (!$customerId || !in_array($requestedStatus, [Order::PAYMENT_STATUS_PAID, Order::PAYMENT_STATUS_PARTIAL], true)) {
            return [$requestedStatus, $cashInput, $onlineInput];
        }

        $reqCash = round(max($cashInput, 0), 2);
        $reqBank = round(max($onlineInput, 0), 2);

        if (!$useCreditBalance) {
            $allocatedCash = $reqCash;
            $allocatedBank = $reqBank;
            $totalAllocated = round($allocatedCash + $allocatedBank, 2);
            if ($totalAllocated <= 0) {
                return [Order::PAYMENT_STATUS_PENDING, 0.0, 0.0];
            }
            if ($totalAllocated >= (round($grandTotal, 2) - 0.01)) {
                return [Order::PAYMENT_STATUS_PAID, $allocatedCash, $allocatedBank];
            }
            return [Order::PAYMENT_STATUS_PARTIAL, $allocatedCash, $allocatedBank];
        }

        $customer = Customer::find($customerId);
        if (!$customer || !$customer->is_credit_customer) {
            $totalAllocated = round($reqCash + $reqBank, 2);
            if ($totalAllocated <= 0) {
                return [Order::PAYMENT_STATUS_PENDING, 0.0, 0.0];
            }
            if ($totalAllocated >= (round($grandTotal, 2) - 0.01)) {
                return [Order::PAYMENT_STATUS_PAID, $reqCash, $reqBank];
            }
            return [Order::PAYMENT_STATUS_PARTIAL, $reqCash, $reqBank];
        }

        $totalAvail = max(0.0, (float) $customer->balance);

        if ($alreadyDebitedForThisSale > 0) {
            $totalAvail += $alreadyDebitedForThisSale;
        }

        $remNeeded = max(0.0, $grandTotal - $reqCash - $reqBank);
        $walletCreditUsed = min($remNeeded, $totalAvail);

        $allocatedCash = round($reqCash + ($reqBank > 0 ? 0 : $walletCreditUsed), 2);
        $allocatedBank = round($reqBank + ($reqBank > 0 ? $walletCreditUsed : 0), 2);
        $totalAllocated = round($allocatedCash + $allocatedBank, 2);

        if ($totalAllocated <= 0) {
            return [Order::PAYMENT_STATUS_PENDING, 0.0, 0.0];
        }

        $finalStatus = ($totalAllocated < (round($grandTotal, 2) - 0.01))
            ? Order::PAYMENT_STATUS_PARTIAL
            : Order::PAYMENT_STATUS_PAID;

        return [$finalStatus, $allocatedCash, $allocatedBank];
    }

    private function resolvePaymentSplit($paymentStatus, float $grandTotal, float $cashAmountInput = 0.0, float $onlineAmountInput = 0.0): array
    {
        $status = (int) $paymentStatus;
        if (!in_array($status, [Order::PAYMENT_STATUS_PAID, Order::PAYMENT_STATUS_PARTIAL], true) || $grandTotal <= 0) {
            return [null, 0.0, 0.0];
        }

        $cash = round(max($cashAmountInput, 0), 2);
        $online = round(max($onlineAmountInput, 0), 2);

        if ($status === Order::PAYMENT_STATUS_PAID) {
            if ($cash > 0 && $online > 0) {
                $paidCash = round(min($cash, $grandTotal), 2);
                $paidOnline = round(max(0, $grandTotal - $paidCash), 2);
            } elseif ($online > 0 && $cash <= 0) {
                $paidOnline = round($grandTotal, 2);
                $paidCash = 0.0;
            } else {
                $paidCash = round($grandTotal, 2);
                $paidOnline = 0.0;
            }
        } else {
            $paidCash = round(min($cash, $grandTotal), 2);
            $paidOnline = round(min($online, max(0, $grandTotal - $paidCash)), 2);
        }

        $paymentMethod = 'cash';
        if ($paidOnline > 0 && $paidCash > 0) {
            $paymentMethod = 'online_cash';
        } elseif ($paidOnline > 0) {
            $paymentMethod = 'online';
        }

        return [$paymentMethod, $paidCash, $paidOnline];
    }

    private function logInventoryChange(int $productId, int $locationId, int $delta, string $description): void
    {
        $inventory = Inventory::where('product_id', $productId)
            ->where('location_id', $locationId)
            ->first();

        if (!$inventory) {
            return;
        }

        $oldQty = $inventory->quantity;
        $inventory->increment('quantity', $delta);
        $newQty = $oldQty + $delta;

        Cache::store('file')->forget('all_mapped_products_sales');
        Cache::forget('all_mapped_products_sales');

        $product = Product::withTrashed()->find($productId);
        $productLabel = $product ? ($product->name . ($product->barcode ? ' (' . $product->barcode . ')' : '')) : "Product #{$productId}";
        $fullDescription = $description . ' [' . $productLabel . ']';

        ActivityLogger::log('Inventory', 'update', $inventory, ['quantity' => $oldQty], ['quantity' => $newQty], $fullDescription);
    }

    /**
     * How many stock units one sold "quantity" unit represents: a chosen
     * custom size (e.g. 6 pcs) for custom_size-mode pair products, 2 for
     * plain pair products sold as a pair, or 1 otherwise.
     */
    private function stockMultiplierFor(int $productId, ?string $pairType, ?float $customSizeValue): float
    {
        if ($customSizeValue !== null && $customSizeValue !== '' && (float) $customSizeValue > 0) {
            return (float) $customSizeValue;
        }

        $product = Product::find($productId);

        if (!$product || !$product->pair_product) {
            return 1.0;
        }

        return $pairType === 'pair' ? 2.0 : 1.0;
    }

    /**
     * For custom_size-mode pair products, make sure the sale line picked a
     * size that matches one of the product's configured custom sizes.
     */
    private function getCustomSizeError(iterable $items): ?string
    {
        foreach ($items as $itemData) {
            $productId = is_array($itemData) ? $itemData['product_id'] : $itemData->product_id;
            $customSizeValue = is_array($itemData) ? ($itemData['custom_size_value'] ?? null) : ($itemData->custom_size_value ?? null);

            $product = Product::find($productId);
            if (!$product || !$product->pair_product) {
                continue;
            }

            $value = ($customSizeValue !== null && $customSizeValue !== '') ? (float) $customSizeValue : null;
            $validSizes = collect($product->custom_sizes ?? [])->pluck('size')->map(fn($s) => (float) $s);

            if (!$value || !$validSizes->contains(fn($s) => abs($s - $value) < 0.001)) {
                return 'Please select a valid size for "' . $product->name . '".';
            }
        }

        return null;
    }

    private function getStockError(iterable $items, int $locationId, array $oldItems = []): ?string
    {
        $requested = [];

        foreach ($items as $item) {
            $productId = (int) (is_array($item) ? $item['product_id'] : $item->product_id);
            $variantId = is_array($item)
                ? ($item['product_variant_id'] ?? null)
                : $item->product_variant_id;
            $variantId = $variantId ? (int) $variantId : null;
            $quantity = (int) (is_array($item) ? $item['quantity'] : $item->quantity);
            $pairType = is_array($item) ? ($item['pair_type'] ?? 'single') : ($item->pair_type ?? 'single');
            $customSizeValue = is_array($item) ? ($item['custom_size_value'] ?? null) : ($item->custom_size_value ?? null);

            $stockQty = (int) round($quantity * $this->stockMultiplierFor($productId, $pairType, $customSizeValue ? (float) $customSizeValue : null));

            $key = $productId . ':' . ($variantId ?? 0);

            if (!isset($requested[$key])) {
                $requested[$key] = [
                    'product_id'        => $productId,
                    'variant_id'        => $variantId,
                    'quantity'          => 0,
                    'custom_size_value' => $customSizeValue ? (float) $customSizeValue : null,
                ];
            }

            $requested[$key]['quantity'] += $stockQty;
        }

        // Quantities restored from previously approved order items to be added back to available stock during validation
        $restoredStock = [];
        foreach ($oldItems as $old) {
            $pId = (int) $old['product_id'];
            $vId = $old['product_variant_id'] ? (int) $old['product_variant_id'] : 0;
            $pair = $old['pair_type'] ?? 'single';
            $cSize = $old['custom_size_value'] ? (float) $old['custom_size_value'] : null;
            $qty = (int) round(((int) $old['quantity']) * $this->stockMultiplierFor($pId, $pair, $cSize));
            $k = $pId . ':' . $vId;
            $restoredStock[$k] = ($restoredStock[$k] ?? 0) + $qty;
        }

        foreach ($requested as $stockRequest) {
            if ($stockRequest['quantity'] <= 0) {
                continue;
            }

            $product = Product::with('variants.attributeValue.attribute')
                ->find($stockRequest['product_id']);

            if (!$product) {
                return 'Selected product was not found.';
            }

            $variantId = $stockRequest['variant_id'];
            $label = $product->name;
            $key = $product->id . ':' . ($variantId ?? 0);
            $extraRestored = $restoredStock[$key] ?? 0;

            if ($variantId) {
                $variant = $product->variants->firstWhere('id', $variantId);
                if (!$variant) {
                    return 'Selected variant does not belong to product "' . $product->name . '".';
                }

                $stockData = $product->getVariantStock($locationId);
                $available = (int) ($stockData['variants'][$variantId] ?? 0) + $extraRestored;
                $attributeName = $variant->attributeValue->attribute->name ?? 'Variant';
                $attributeValue = $variant->attributeValue->value ?? $variantId;
                $label .= ' (' . $attributeName . ': ' . $attributeValue . ')';
            } else {
                $available = (int) (Inventory::where('product_id', $product->id)
                    ->where('location_id', $locationId)
                    ->value('quantity') ?? 0) + $extraRestored;
            }

            if ($available < $stockRequest['quantity']) {
                $cSize = $stockRequest['custom_size_value'] ?? null;
                $availFormatted = format_stock_quantity($product, $available, $cSize);
                $reqFormatted   = format_stock_quantity($product, $stockRequest['quantity'], $cSize);
                return 'Product "' . $label . '" only has ' . $availFormatted
                    . ' in stock; ' . $reqFormatted . ' requested.';
            }
        }

        return null;
    }

    private function getMinPriceError(iterable $items, string $orderDiscountType = 'flat', float $orderDiscountValue = 0): ?string
    {
        $itemsTotal = 0.0;
        $minFloorTotal = 0.0;
        $hasItems = false;

        foreach ($items as $itemData) {
            $productId = is_array($itemData) ? $itemData['product_id'] : $itemData->product_id;
            $variantId = is_array($itemData) ? ($itemData['product_variant_id'] ?? null) : $itemData->product_variant_id;
            $qty = (int) (is_array($itemData) ? $itemData['quantity'] : $itemData->quantity);
            $price = (float) (is_array($itemData) ? $itemData['price'] : $itemData->price);
            $mrp = isset($itemData['mrp']) && $itemData['mrp'] !== '' ? (float) $itemData['mrp'] : null;
            $discVal = (float) (is_array($itemData) ? ($itemData['discount_value'] ?? 0) : ($itemData->discount_value ?? 0));
            $discType = is_array($itemData) ? ($itemData['discount_type'] ?? 'flat') : ($itemData->discount_type ?? 'flat');

            if ($qty <= 0) {
                continue;
            }
            $hasItems = true;

            $basePrice = ($mrp !== null && $mrp > 0) ? $mrp : $price;
            $subtotal = $qty * $basePrice;
            $discAmount = $discType === 'percentage' ? $subtotal * ($discVal / 100) : $discVal;
            if ($discAmount > $subtotal) {
                $discAmount = $subtotal;
            }
            $itemTotal = $subtotal - $discAmount;
            $itemsTotal += $itemTotal;

            if ($variantId) {
                $variant = ProductVariant::with('attributeValue.attribute')->find($variantId);
                $purchasePrice = $variant->purchase_price ?? null;
                $product = $variant->product ?? Product::find($productId);
                $label = ($product->name ?? 'Product');
                if ($variant && $variant->attributeValue) {
                    $label .= ' (' . ($variant->attributeValue->attribute->name ?? 'Variant') . ': ' . $variant->attributeValue->value . ')';
                }
            } else {
                $product = Product::find($productId);
                $purchasePrice = $product->purchase_price ?? null;
                $label = $product->name ?? 'Product';
            }

            $bypass = (bool) ($product->bypass_min_price ?? false);

            if ($bypass) {
                if ($itemTotal < 0) {
                    return 'Item amount cannot be negative.';
                }
                continue;
            }

            if ($purchasePrice === null) {
                continue;
            }

            if (!empty($product->pair_product)) {
                $customSizes = !empty($variant->custom_sizes) ? $variant->custom_sizes : ($product->custom_sizes ?? []);
                if (!empty($customSizes) && (is_array($customSizes) || $customSizes instanceof \Illuminate\Support\Collection)) {
                    $sizes = collect($customSizes)->map(function ($s) {
                        return (float) (is_array($s) ? ($s['size'] ?? 0) : (is_object($s) ? ($s->size ?? 0) : $s));
                    })->filter(fn($s) => $s > 0);
                    $maxSize = $sizes->count() > 0 ? $sizes->max() : 2.0;
                    $customSizeValRaw = is_array($itemData) ? ($itemData['custom_size_value'] ?? null) : ($itemData->custom_size_value ?? null);
                    $customSizeVal = !empty($customSizeValRaw) ? (float) $customSizeValRaw : $maxSize;
                    if ($maxSize > 0) {
                        $purchasePrice = $purchasePrice * ($customSizeVal / $maxSize);
                    }
                } else {
                    $isPairRaw = is_array($itemData) ? ($itemData['pair_type'] ?? null) : ($itemData->pair_type ?? null);
                    $isPair = isset($isPairRaw) && $isPairRaw === 'pair';
                    if (!$isPair) {
                        $purchasePrice = $purchasePrice / 2.0;
                    }
                }
            }

            $minTotal = $qty * $purchasePrice * 1.1;
            $minFloorTotal += $minTotal;

            if ($discVal > 0 && $itemTotal < $minTotal - 0.01) {
                return 'Discount cannot be applied to this order.';
            }
        }

        $orderDiscountAmount = 0.0;
        if ($orderDiscountValue > 0) {
            $orderDiscountAmount = $orderDiscountType === 'percentage'
                ? $itemsTotal * ($orderDiscountValue / 100)
                : $orderDiscountValue;
        }
        if ($orderDiscountAmount > $itemsTotal) {
            $orderDiscountAmount = $itemsTotal;
        }

        $finalAmount = $itemsTotal - $orderDiscountAmount;

        if ($hasItems && $finalAmount < 0) {
            return 'Order total cannot be negative.';
        }

        $hasAnyDiscount = ($orderDiscountValue > 0);
        foreach ($items as $item) {
            if (!empty($item['discount_value']) && (float) $item['discount_value'] > 0) {
                $hasAnyDiscount = true;
                break;
            }
        }

        if ($hasAnyDiscount && $minFloorTotal > 0 && $finalAmount < $minFloorTotal - 0.01) {
            return 'Discount cannot be applied to this order.';
        }

        return null;
    }

    public function approveCancellation(Order $sale)
    {
        $this->authorize('edit sales status');

        if (!can_modify_past_date_record($sale->created_at)) {
            return response()->json(['status' => 'error', 'message' => 'You do not have permission to edit past date records.'], 403);
        }

        $cancellationRequest = OrderCancellationRequest::where('order_id', $sale->id)
            ->where('status', OrderCancellationRequest::STATUS_PENDING)
            ->first();

        if (!$cancellationRequest) {
            return response()->json(['status' => 'error', 'message' => 'No pending cancellation request found.'], 404);
        }

        try {
            DB::beginTransaction();

            $refundAmount = (float) $sale->final_amount;
            $shippingDeducted = 0.0;
            $shippedOrLater = in_array((int) $sale->status, [Order::STATUS_SHIPPED, Order::STATUS_OUT_FOR_DELIVERY, Order::STATUS_DELIVERED], true);

            if ($shippedOrLater) {
                // Find state shipping charge
                $address = CustomerAddress::find($sale->customer_address_id);
                if ($address && $address->state) {
                    $state = State::where('name', $address->state)->first();
                    if ($state) {
                        $shippingDeducted = (float) $state->shipping_charge;
                    }
                }
                $refundAmount = max(0.0, $refundAmount - $shippingDeducted);
            }

            $refundGatewayId = null;

            // Trigger Razorpay refund if paid online and Razorpay order exists
            $payment = $sale->payment;
            if ($payment && $payment->gateway === 'razorpay' && !empty($payment->gateway_payment_id) && $payment->status === OrderPayment::STATUS_CAPTURED) {
                $paymentMode = Setting::getValue('razorpay_payment_mode', 'test');
                $razorpayKeyId = Setting::getValue($paymentMode === 'live' ? 'razorpay_live_key_id' : 'razorpay_test_key_id', '');
                $razorpayKeySecret = Setting::getValue($paymentMode === 'live' ? 'razorpay_live_key_secret' : 'razorpay_test_key_secret', '');

                if (empty($razorpayKeyId) || empty($razorpayKeySecret)) {
                    throw new \Exception('Razorpay credentials are not configured.');
                }

                // Razorpay expects amount in paise
                $refundAmountInPaise = round($refundAmount * 100);

                if ($refundAmountInPaise > 0) {
                    $response = Http::withBasicAuth($razorpayKeyId, $razorpayKeySecret)
                        ->post("https://api.razorpay.com/v1/payments/{$payment->gateway_payment_id}/refund", [
                            'amount' => $refundAmountInPaise,
                            'speed' => 'normal',
                        ]);

                    if ($response->failed()) {
                        Log::error('Razorpay Refund API Failed: ' . $response->body());
                        throw new \Exception('Razorpay Refund failed: ' . ($response->json('error.description') ?? 'Unknown error'));
                    }

                    $refundData = $response->json();
                    $refundGatewayId = $refundData['id'] ?? null;
                }

                // Update payment record to refunded
                $payment->update([
                    'status' => OrderPayment::STATUS_REFUNDED
                ]);

                // Create a new refunded transaction entry
                OrderPayment::create([
                    'order_id' => $sale->id,
                    'gateway' => 'razorpay',
                    'gateway_order_id' => $payment->gateway_order_id,
                    'gateway_payment_id' => $payment->gateway_payment_id,
                    'status' => OrderPayment::STATUS_REFUNDED,
                    'amount' => -$refundAmount,
                    'currency' => $payment->currency ?? 'INR',
                ]);
            }

            // Restore Stock/Inventory
            foreach ($sale->items as $item) {
                $stockRestore = (int) round($item->quantity * $this->stockMultiplierFor((int) $item->product_id, $item->pair_type, $item->custom_size_value));
                Inventory::where('product_id', $item->product_id)
                    ->where('location_id', $sale->location_id)
                    ->increment('quantity', $stockRestore);
            }

            // Update cancellation request status
            $cancellationRequest->update([
                'status' => OrderCancellationRequest::STATUS_APPROVED,
                'refund_amount' => $refundAmount,
                'refund_gateway_id' => $refundGatewayId,
            ]);

            // Update order status
            Order::withoutActivityLogging(fn() => $sale->update([
                'status' => Order::STATUS_CANCELLED,
                'payment_status' => Order::PAYMENT_STATUS_PENDING,
                'cancellation_reason' => $cancellationRequest->cancellation_reason,
            ]));

            DB::commit();

            // Send status mail
            if ($sale->customer && $sale->customer->email) {
                try {
                    Mail::to($sale->customer->email)->send(new OrderStatusMail($sale->fresh(['customer'])));
                } catch (\Exception $mailEx) {
                    Log::error('Failed to send cancellation approval email: ' . $mailEx->getMessage());
                }
            }

            // Log activity
            ActivityLogger::log('Sales', 'update', $sale, null, null, 'Cancellation request approved & order cancelled. Refund processed: ₹' . $refundAmount);

            return response()->json([
                'status' => 'success',
                'message' => 'Cancellation request approved. Refund processed: ₹' . number_format($refundAmount, 2),
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Cancellation Approval Failed: ' . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to approve cancellation: ' . $e->getMessage()
            ], 500);
        }
    }

    public function rejectCancellation(Order $sale)
    {
        $this->authorize('edit sales status');

        if (!can_modify_past_date_record($sale->created_at)) {
            return response()->json(['status' => 'error', 'message' => 'You do not have permission to edit past date records.'], 403);
        }

        $cancellationRequest = OrderCancellationRequest::where('order_id', $sale->id)
            ->where('status', OrderCancellationRequest::STATUS_PENDING)
            ->first();

        if (!$cancellationRequest) {
            return response()->json(['status' => 'error', 'message' => 'No pending cancellation request found.'], 404);
        }

        try {
            $cancellationRequest->update([
                'status' => OrderCancellationRequest::STATUS_REJECTED,
            ]);

            ActivityLogger::log('Sales', 'update', $sale, null, null, 'Cancellation request rejected.');

            return response()->json([
                'status' => 'success',
                'message' => 'Cancellation request rejected successfully.',
            ]);
        } catch (\Exception $e) {
            Log::error('Cancellation Rejection Failed: ' . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to reject cancellation: ' . $e->getMessage()
            ], 500);
        }
    }

    public function returnSale(Request $request, Order $sale)
    {
        $this->authorize('return sales');

        if (!can_modify_past_date_record($sale->created_at)) {
            return response()->json([
                'status' => 'error',
                'message' => 'You do not have permission to edit past date records.',
            ], 403);
        }

        $authUser = auth()->user();
        if ($authUser->location_id && !$authUser->hasRole('super-admin') && (int) $sale->location_id !== (int) $authUser->location_id) {
            return response()->json([
                'status' => 'error',
                'message' => 'You can only process returns for your assigned location.',
            ], 403);
        }

        if ((int) $sale->status === Order::STATUS_CANCELLED) {
            return response()->json([
                'status' => 'error',
                'message' => 'This sale has already been returned / cancelled.',
            ], 422);
        }

        if (($sale->source ?? 'POS') === 'ONLINE') {
            return response()->json([
                'status'  => 'error',
                'message' => 'Online orders cannot be returned through this flow.',
            ], 422);
        }

        try {
            DB::transaction(function () use ($sale, $request) {
                $sale->load('items');
                $oldStatus = (int) $sale->status;
                $oldPaymentStatus = (int) $sale->payment_status;

                // 1. Restore Inventory Stock
                $deductedGroup = [Order::STATUS_APPROVE, Order::STATUS_SHIPPED, Order::STATUS_OUT_FOR_DELIVERY, Order::STATUS_DELIVERED];
                if (in_array($oldStatus, $deductedGroup, true)) {
                    foreach ($sale->items as $item) {
                        $stockRestore = (int) round($item->quantity * $this->stockMultiplierFor((int) $item->product_id, $item->pair_type, $item->custom_size_value));
                        $this->logInventoryChange(
                            (int) $item->product_id,
                            (int) $sale->location_id,
                            $stockRestore,
                            'Stock restored for returned sale #' . $sale->order_no
                        );
                        $unitPrice = $stockRestore > 0 ? ((float) $item->purchase_price / $stockRestore) : (float) $item->purchase_price;
                        PurchaseBatchService::addBatchStock(
                            (int) $sale->location_id,
                            (int) $item->product_id,
                            !empty($item->product_variant_id) ? (int) $item->product_variant_id : null,
                            $item->purchase_item_id,
                            $unitPrice,
                            (float) $stockRestore
                        );
                    }
                }

                // 2. Balance Reversal
                $sale->update([
                    'status' => Order::STATUS_CANCELLED,
                    'payment_status' => Order::PAYMENT_STATUS_PENDING,
                    'cancellation_reason' => $request->input('reason', 'Sale Returned by Customer'),
                ]);

                ActivityLogger::log(
                    'Sales',
                    'return',
                    $sale,
                    ['status' => $oldStatus, 'payment_status' => $oldPaymentStatus],
                    ['status' => Order::STATUS_CANCELLED, 'payment_status' => Order::PAYMENT_STATUS_PENDING],
                    'Sale #' . $sale->order_no . ' returned. Inventory stock restored and balances reverted.'
                );
            });

            Cache::forget('dashboard_super_admin_data');
            if ($sale->location_id) {
                Cache::forget("dashboard_location_data_{$sale->location_id}");
            }

            return response()->json([
                'status' => 'success',
                'message' => 'Sale #' . $sale->order_no . ' returned successfully. Stock and balances have been reverted.',
            ]);
        } catch (\Throwable $e) {
            Log::error('Sale Return Failed: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => 'error',
                'message' => 'Something went wrong. Please try again.',
            ], 500);
        }
    }

    public function paymentHistory(Order $sale)
    {
        $this->authorize('view sales');

        $isPending = (int) ($sale->payment_status ?? 1) === Order::PAYMENT_STATUS_PENDING;

        $paidCash = $isPending ? 0.0 : (float) ($sale->paid_cash_amount ?? 0);
        $paidOnline = $isPending ? 0.0 : (float) ($sale->paid_online_amount ?? 0);
        $totalPaid = $paidCash + $paidOnline;
        $grandTotal = (float) ($sale->final_amount ?? 0);
        $balanceDue = max(0, $grandTotal - $totalPaid);

        $dbPayments = $isPending ? collect() : $sale->salePayments()->with('createdBy')->get();

        if ($dbPayments->isNotEmpty()) {
            $payments = $dbPayments->map(function ($payment) {
                $c = (float)($payment->cash_amount ?? 0);
                $o = (float)($payment->online_amount ?? 0);
                $methodStr = '';
                if ($c > 0 && $o > 0) {
                    $methodStr = ' (Cash: ' . format_price($c) . ' + Online: ' . format_price($o) . ')';
                } elseif ($o > 0) {
                    $methodStr = ' (Online)';
                } elseif ($c > 0) {
                    $methodStr = ' (Cash)';
                }

                return [
                    'amount' => format_price($payment->amount) . $methodStr,
                    'date'   => $payment->created_at->format('d M Y, h:i A'),
                ];
            });
        } else {
            $payments = [];
            if ($totalPaid > 0) {
                $paymentDate = $sale->updated_at ? $sale->updated_at->format('d M Y, h:i A') : $sale->created_at->format('d M Y, h:i A');
                $methodStr = '';
                if ($paidCash > 0 && $paidOnline > 0) {
                    $methodStr = ' (Cash: ' . format_price($paidCash) . ' + Online: ' . format_price($paidOnline) . ')';
                } elseif ($paidOnline > 0) {
                    $methodStr = ' (Online)';
                } elseif ($paidCash > 0) {
                    $methodStr = ' (Cash)';
                }

                $payments[] = [
                    'amount' => format_price($totalPaid) . $methodStr,
                    'date'   => $paymentDate,
                ];
            }
        }

        return response()->json([
            'status' => 'success',
            'data'   => [
                'total_amount'    => format_price($grandTotal),
                'paid_amount'     => format_price($totalPaid),
                'balance_due'     => format_price($balanceDue),
                'balance_due_raw' => $balanceDue,
                'payments'        => $payments,
            ],
        ]);
    }

    public function getAllMappedProductsJson()
    {
        return response()->json($this->getAllMappedProductsForSales());
    }

    private function getAllMappedProductsForSales()
    {
        Cache::store('file')->forget('all_mapped_products_sales');
        return Cache::store('file')->remember('all_mapped_products_sales', 1800, function () {
            $products = Product::with([
                'variants.attributeValue.attribute',
                'variants.primaryImage',
                'primaryImage',
                'inventories',
            ])->where('status', 1)->orderBy('name')->get();

            Product::preloadVariantStock($products);

            $allProducts = $products->map(function ($p) {
                $data = [
                    'id'               => $p->id,
                    'name'             => $p->name,
                    'price'            => $p->sale_price,
                    'barcode'          => $p->barcode,
                    'label'            => $p->barcode ? ($p->name . ' (' . $p->barcode . ')') : $p->name,
                    'type'             => $p->type,
                    'image'            => $p->primaryImage ? $p->primaryImage->image_url : null,
                    'pair_product'     => (bool) $p->pair_product,
                    'pair_mode'        => $p->pair_mode,
                    'custom_sizes'     => $p->custom_sizes ?? [],
                    'single_price'     => $p->sale_price,
                    'mrp'              => $p->mrp,
                    'purchase_price'   => $p->purchase_price,
                    'bypass_min_price' => (bool) $p->bypass_min_price,
                ];

                if ($p->type === 'variable') {
                    $data['variants'] = $p->variants->filter(function ($v) {
                        return $v->status == 1;
                    })->values()->map(function ($v) {
                        return [
                            'id'                 => $v->id,
                            'attribute_value_id' => $v->attribute_value_id,
                            'barcode'            => $v->barcode,
                            'purchase_price'     => $v->purchase_price,
                            'sale_price'         => $v->sale_price,
                            'mrp'                => $v->mrp,
                            'custom_sizes'       => $v->custom_sizes ?? [],
                            'attr_name'          => $v->attributeValue->attribute->name ?? '',
                            'value_name'         => $v->attributeValue->value ?? '',
                            'image'              => $v->primaryImage ? $v->primaryImage->image_url : null,
                        ];
                    })->all();
                }

                $stockByLocation = [];
                if ($p->type === 'variable') {
                    $variantStock = $p->getVariantStock();
                    foreach ($variantStock as $locId => $locData) {
                        $vData = $locData['variants'] ?? [];
                        $allVarZero = true;
                        foreach ($vData as $vId => $vStk) {
                            if ($vStk > 0) { $allVarZero = false; break; }
                        }
                        if ($allVarZero) {
                            $invQty = (int) ($p->inventories->firstWhere('location_id', $locId)->quantity ?? 0);
                            $fallbackQty = max($invQty, (int) ($locData['parent'] ?? 0));
                            if ($fallbackQty > 0) {
                                foreach ($vData as $vId => $vStk) {
                                    $vData[$vId] = $fallbackQty;
                                }
                            }
                        }
                        $stockByLocation[$locId] = [
                            'parent'   => $locData['parent'],
                            'variants' => $vData,
                        ];
                    }
                } else {
                    foreach ($p->inventories as $inv) {
                        $stockByLocation[$inv->location_id] = $inv->quantity;
                    }
                }
                $data['stock_by_location'] = $stockByLocation;

                return $data;
            })->values()->all();

            Product::clearPreloadedVariantStock();

            return $allProducts;
        });
    }

    public function getProductBatches(\Illuminate\Http\Request $request)
    {
        $productId = (int) $request->input('product_id');
        $variantId = $request->filled('product_variant_id') ? (int) $request->input('product_variant_id') : null;
        $locationId = $request->filled('location_id') ? (int) $request->input('location_id') : null;
        $excludeOrderId = $request->filled('exclude_order_id') ? (int) $request->input('exclude_order_id') : null;

        if (!$productId) {
            return response()->json(['status' => 'error', 'batches' => []]);
        }

        $batches = PurchaseBatchService::getAvailableBatches($productId, $variantId, $locationId, $excludeOrderId);

        return response()->json([
            'status' => 'success',
            'batches' => $batches
        ]);
    }
}
