<?php

namespace App\Http\Controllers;

use App\Models\Attribute;
use App\Models\BranchBalanceTransfer;
use App\Models\BulkPurchasePayment;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerBalanceTransaction;
use App\Models\Expense;
use App\Models\Inventory;
use App\Models\Location;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\Purchase;
use App\Models\PurchaseBill;
use App\Models\PurchaseBillItem;
use App\Models\PurchaseItem;
use App\Models\PurchasePayment;
use App\Models\SalePayment;
use App\Models\LocationBalanceTransaction;
use App\Models\SubCategory;
use App\Models\Supplier;
use App\Services\ActivityLogger;
use App\Services\ReportExportService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;

class ReportController extends Controller
{
    protected $exportService;

    public function __construct(ReportExportService $exportService)
    {
        $this->exportService = $exportService;
    }

    public function products()
    {
        $this->authorize('view product reports');

        $categories = Category::where('status', 1)->orderBy('name')->get();
        $subCategories = SubCategory::where('status', 1)->orderBy('name')->get();

        $categoryChartData = SubCategory::withCount('products')
            ->having('products_count', '>', 0)
            ->orderByDesc('products_count')
            ->take(10)
            ->pluck('products_count', 'name')
            ->toArray();

        if (empty($categoryChartData)) {
            $categoryChartData = Product::select('category_id', DB::raw('COUNT(*) as total'))
                ->groupBy('category_id')
                ->take(10)
                ->get()
                ->mapWithKeys(function ($p) {
                    return [$p->category->name ?? 'Default' => (int) $p->total];
                })
                ->toArray();
        }

        $top10Products = Product::select('products.id', 'products.name', DB::raw('COALESCE(SUM(inventories.quantity), 0) as stock'))
            ->leftJoin('inventories', 'products.id', '=', 'inventories.product_id')
            ->groupBy('products.id', 'products.name')
            ->orderByDesc('stock')
            ->take(10)
            ->get();

        $top10ChartData = [];
        foreach ($top10Products as $p) {
            $top10ChartData[] = [
                'name' => (string) $p->name,
                'stock' => (int) max(1, $p->stock),
            ];
        }

        $totalProducts = Product::count();
        $activeProductCount = Product::where('status', 1)->count();
        $soldoutProductCount = Product::where('status', 1)
            ->whereDoesntHave('inventories', fn($q) => $q->where('quantity', '>', 0))
            ->count();

        return view('reports.products', [
            'categories' => $categories,
            'subCategories' => $subCategories,
            'totalProducts' => $totalProducts,
            'activeProductCount' => $activeProductCount,
            'soldoutProductCount' => $soldoutProductCount,
            'categoryChartData' => $categoryChartData,
            'top10ChartData' => $top10ChartData,
        ]);
    }

    private function reportVariantBarcode(Request $request): ?string
    {
        $search = trim((string) $request->input('search.value', ''));

        return $search === '' ? null : ProductVariant::where('barcode', $search)->value('barcode');
    }

    public function productsData(Request $request)
    {
        $this->authorize('view product reports');

        $user = auth()->user();
        $isRestricted = $user->location_id && !$user->hasRole('super-admin');
        $locationId = $isRestricted ? $user->location_id : null;
        $variantBarcode = $this->reportVariantBarcode($request);

        $query = Product::with(['category', 'subCategory', 'primaryImage', 'inventories'])
            ->when($request->category_id, fn($q) => $q->where('products.category_id', $request->category_id))
            ->when($request->sub_category_id, fn($q) => $q->where('products.sub_category_id', $request->sub_category_id));

        if ($variantBarcode !== null) {
            $query->withWhereHas('variants', fn ($variants) => $variants->where('barcode', $variantBarcode)
                ->when($request->status, fn ($q) => $q->where('status', $request->status))
                ->with('attributeValue.attribute'));
        } else {
            $query->with('variants.attributeValue.attribute')
                ->when($request->status, fn($q) => $q->where('products.status', $request->status))
                ->when($request->input('search.value'), function ($q, $search) {
                    $q->where(function ($sub) use ($search) {
                        $sub->where('products.name', 'like', "%{$search}%")
                            ->orWhere('products.barcode', 'like', "%{$search}%")
                            ->orWhereHas('variants', fn ($vq) => $vq->where('barcode', 'like', "%{$search}%"));
                    });
                });
        }

        $recordsTotal = Product::count();
        $recordsFiltered = (clone $query)->count();

        $start = (int) $request->input('start', 0);
        $length = (int) $request->input('length', 25);
        if ($length <= 0) {
            $length = 25;
        }

        $orderColumnMap = [
            1 => 'name',
            2 => 'barcode',
            3 => 'sub_category',
            4 => 'purchase_price',
            5 => 'sale_price',
            6 => 'margin',
            7 => 'stock',
            8 => 'status',
        ];

        $orderArr = $request->input('order', []);
        $sortKey = 'name';
        $sortDir = 'asc';
        if (!empty($orderArr) && isset($orderArr[0]['column'], $orderArr[0]['dir'])) {
            $colIdx = (int) $orderArr[0]['column'];
            $dir = strtolower($orderArr[0]['dir']) === 'desc' ? 'desc' : 'asc';
            if (isset($orderColumnMap[$colIdx])) {
                $sortKey = $orderColumnMap[$colIdx];
                $sortDir = $dir;
            }
        }

        if ($sortKey === 'sub_category') {
            $query->leftJoin('sub_categories as sc', 'products.sub_category_id', '=', 'sc.id')
                  ->select('products.*')
                  ->orderBy('sc.name', $sortDir);
        } elseif ($sortKey === 'margin') {
            $query->orderByRaw('(products.sale_price - products.purchase_price) ' . $sortDir);
        } elseif ($sortKey === 'stock') {
            $query->orderByRaw('(SELECT COALESCE(SUM(quantity), 0) FROM inventories WHERE inventories.product_id = products.id) ' . $sortDir);
        } else {
            $query->orderBy("products.{$sortKey}", $sortDir);
        }
        $query->orderBy('products.id', 'desc');

        $products = $query
            ->skip($start)
            ->take($length)
            ->get();

        Product::preloadVariantStock($products);

        $data = [];
        $index = $start + 1;

        foreach ($products as $product) {
            $matchedVariant = $variantBarcode !== null ? $product->variants->first() : null;
            $displayItem = $matchedVariant ?? $product;
            $margin = (float) $displayItem->sale_price - (float) $displayItem->purchase_price;
            $marginPct = $displayItem->purchase_price > 0 ? round(($margin / $displayItem->purchase_price) * 100, 1) : 0;
            $displayName = $product->name;

            $variantsData = [];
            if ($product->type === 'variable') {
                $variantStock = $product->getVariantStock($locationId);
                $stockByLoc = $locationId ? [$locationId => $variantStock] : $variantStock;

                $parentStock = 0;
                foreach ($stockByLoc as $locData) {
                    if (!$locData)
                        continue;
                    $vSum = array_sum($locData['variants'] ?? []);
                    $parentStock += $vSum > 0 ? $vSum : max(0, (int) ($locData['parent'] ?? 0));
                }
                if ($parentStock <= 0) {
                    $parentStock = (int) $product
                        ->inventories
                        ->when($locationId, fn($col) => $col->where('location_id', $locationId))
                        ->sum('quantity');
                }

                foreach ($product->variants as $vIndex => $v) {
                    $vStock = 0;
                    foreach ($stockByLoc as $locData) {
                        if (!$locData)
                            continue;
                        $vStock += max(0, (int) ($locData['variants'][$v->id] ?? 0));
                    }

                    $vMargin = (float) $v->sale_price - (float) $v->purchase_price;
                    $vMarginPct = $v->purchase_price > 0 ? round(($vMargin / $v->purchase_price) * 100, 1) : 0;
                    $attrName = $v->attributeValue->attribute->name ?? '';
                    $valName = $v->attributeValue->value ?? '';

                    if ($matchedVariant) {
                        $parentStock = $vStock;
                        $displayName .= " ({$attrName}: {$valName})";
                        continue;
                    }

                    $variantsData[] = [
                        'index' => $vIndex + 1,
                        'name' => "{$attrName}: {$valName}",
                        'barcode' => $v->barcode,
                        'purchase_price' => format_price($v->purchase_price),
                        'sale_price' => format_price($v->sale_price),
                        'margin_badge' => '<span class="badge ' . ($vMargin >= 0 ? 'bg-label-success' : 'bg-label-danger') . '">' . format_price($vMargin) . ' (' . $vMarginPct . '%)</span>',
                        'stock_badge' => '<span class="badge ' . ($vStock > 0 ? 'bg-label-success' : 'bg-label-danger') . '">' . ($vStock > 0 ? $vStock : 'SOLD OUT') . '</span>',
                        'status_badge' => status_badge($v->status)
                    ];
                }
            } else {
                $parentStock = (int) $product
                    ->inventories
                    ->when($locationId, fn($col) => $col->where('location_id', $locationId))
                    ->sum('quantity');
            }

            $hasVariants = count($variantsData) > 0;
            $nameHtml = '<div class="d-flex align-items-center">';
            if ($hasVariants) {
                $nameHtml .= '<button type="button" class="btn btn-icon btn-sm variant-toggle me-2" data-product-id="' . $product->id . '" aria-expanded="false"><i class="ti ti-chevron-right"></i></button>';
            } else {
                $nameHtml .= '<span class="me-2" style="width: 24px;"></span>';
            }
            $nameHtml .= '<img src="' . $product->primary_image_url . '" alt="' . e($product->name) . '" class="rounded me-2 product-thumbnail" style="width: 32px; height: 32px; object-fit: cover;">';
            $nameHtml .= '<a href="' . route('admin.products.show', $product->id) . '" class="fw-semibold mb-0">' . e($displayName) . '</a></div>';

            $data[] = [
                'index'              => $index++,
                'id'                 => $product->id,
                'name'               => $nameHtml,
                'raw_name'           => $displayName,
                'barcode'            => '<code>' . e($displayItem->barcode) . '</code>',
                'raw_barcode'        => $displayItem->barcode,
                'sub_category'       => ($product->subCategory->name ?? null) ? '<span class="badge bg-label-info">' . e($product->subCategory->name) . '</span>' : '<span class="text-muted small">-</span>',
                'purchase_price'     => format_price($displayItem->purchase_price),
                'raw_purchase_price' => (float) $displayItem->purchase_price,
                'sale_price'         => format_price($displayItem->sale_price),
                'raw_sale_price'     => (float) $displayItem->sale_price,
                'margin_badge'       => '<span class="badge ' . ($margin >= 0 ? 'bg-label-success' : 'bg-label-danger') . '">' . format_price($margin) . ' (' . $marginPct . '%)</span>',
                'raw_margin'         => round($margin, 2),
                'stock_badge'        => '<span class="badge ' . ($parentStock > 0 ? 'bg-label-success' : 'bg-label-danger') . '">' . ($parentStock > 0 ? $product->formatStockDisplay($parentStock) : 'SOLD OUT') . '</span>',
                'raw_stock'          => (int) $parentStock,
                'status_badge'       => status_badge($displayItem->status),
                'variants'           => $variantsData,
                'has_variants'       => $hasVariants
            ];
        }

        return response()->json([
            'draw' => (int) $request->input('draw', 1),
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'data' => $data,
        ]);
    }

    public function stockInventory(Request $request)
    {
        $this->authorize('view stock inventory reports');

        $user = auth()->user();
        $isRestricted = $user->location_id && !$user->hasRole('super-admin');
        $locationId = $isRestricted ? $user->location_id : ($request->query('location_id') ? (int)$request->query('location_id') : null);

        $fromDate = $request->query('from_date');
        $toDate = $request->query('to_date');

        if ($isRestricted) {
            $locations = Location::where('id', $user->location_id)->get();
        } else {
            $locations = Location::where('status', 1)->orderBy('name')->get();
        }
        $categories = Category::where('status', 1)->orderBy('name')->get();
        $subCategoriesByCategory = SubCategory::where('status', SubCategory::STATUS_ACTIVE)
            ->whereIn('category_id', $categories->modelKeys())
            ->orderBy('name')
            ->get(['id', 'category_id', 'name'])
            ->groupBy('category_id')
            ->map(fn ($subCategories) => $subCategories->map->only(['id', 'name']));

        $activeProductCount = Product::where('status', 1)->count();
        $soldoutProductCount = Product::where('status', 1)
            ->whereDoesntHave('inventories', function ($q) use ($locationId) {
                $q->where('quantity', '>', 0);
                if ($locationId) {
                    $q->where('location_id', $locationId);
                }
            })
            ->count();

        $locationChartData = [];
        foreach ($locations as $location) {
            $locationChartData[] = [
                'name' => $location->name,
                'stock' => (int) Inventory::where('location_id', $location->id)->sum('quantity'),
            ];
        }

        $top10Products = Product::select('products.id', 'products.name', DB::raw('COALESCE(SUM(inventories.quantity), 0) as stock'))
            ->leftJoin('inventories', 'products.id', '=', 'inventories.product_id')
            ->when($locationId, fn($q) => $q->where('inventories.location_id', $locationId))
            ->groupBy('products.id', 'products.name')
            ->orderByDesc('stock')
            ->take(10)
            ->get();

        $top10Breakdown = Inventory::whereIn('product_id', $top10Products->pluck('id'))
            ->when($locationId, fn($q) => $q->where('location_id', $locationId))
            ->get()
            ->groupBy('product_id');

        $stackedChartData = [];
        foreach ($top10Products as $p) {
            $row = ['name' => $p->name];
            $productInv = $top10Breakdown->get($p->id, collect());
            foreach ($locations as $location) {
                $row[$location->id] = (int) $productInv->where('location_id', $location->id)->sum('quantity');
            }
            $stackedChartData[] = $row;
        }

        $lowStockCount = Inventory::when($locationId, fn($q) => $q->where('location_id', $locationId))
            ->select('product_id', DB::raw('SUM(quantity) as total'))
            ->groupBy('product_id')
            ->havingRaw('SUM(quantity) > 0 AND SUM(quantity) <= 5')
            ->get()
            ->count();

        $overallTotals = $this->computeStockTotals(Product::query(), $locations, $locationId);
        $attributes = Attribute::where('status', Attribute::STATUS_ACTIVE)
            ->with('values')
            ->orderBy('name')
            ->get();

        return view('reports.stock-inventory', [
            'locations' => $locations,
            'categories' => $categories,
            'subCategoriesByCategory' => $subCategoriesByCategory,
            'attributes' => $attributes,
            'activeProductCount' => $activeProductCount,
            'soldoutProductCount' => $soldoutProductCount,
            'lowStockCount' => $lowStockCount,
            'locationChartData' => $locationChartData,
            'stackedChartData' => $stackedChartData,
            'totalStockDisplay' => $overallTotals['qty_total'],
            'totalPurchaseValueDisplay' => format_price($overallTotals['purchase_total']),
            'totalMrpValueDisplay' => format_price($overallTotals['mrp_total']),
            'isRestricted' => $isRestricted,
            'fromDate' => $fromDate,
            'toDate' => $toDate,
        ]);
    }

    private function stockInventoryFilteredQuery(Request $request, ?int $locationId = null, ?array &$variantMatches = null)
    {
        $user = auth()->user();
        $isRestricted = $user->location_id && !$user->hasRole('super-admin');
        $effectiveLocationId = $isRestricted ? $user->location_id : ($request->input('location_id') ? (int) $request->input('location_id') : $locationId);

        [$stockExprSql, $stockExprBindings] = $this->stockTotalSubquery($effectiveLocationId);
        [$lastPurchaseExprSql, $lastPurchaseExprBindings] = $this->lastPurchaseSubquery();

        $categoryId = $request->input('category_id');
        $subCategoryId = $request->integer('sub_category_id');
        $stockFilter = $request->input('stock');
        $attributeId = $request->integer('attribute_id');
        $attributeValueId = $request->integer('attribute_value_id');
        $variantBarcode = $this->reportVariantBarcode($request);
        $filterByVariant = $attributeId || $attributeValueId || $variantBarcode !== null;
        $minAge = $request->input('min_age');
        $fromDate = $request->input('from_date');
        $toDate = $request->input('to_date');
        $search = $request->input('search.value');
        $hasDateFilter = $fromDate || $toDate;

        $query = Product::query()
            ->when($categoryId, fn($q) => $q->where('products.category_id', $categoryId))
            ->when($subCategoryId, fn($q) => $q->where('products.sub_category_id', $subCategoryId))
            ->when($variantBarcode === null && $search !== null && $search !== '', function ($q) use ($search) {
                $q->where(function ($sub) use ($search) {
                    $sub
                        ->where('name', 'like', "%{$search}%")
                        ->orWhere('barcode', 'like', "%{$search}%")
                        ->orWhereHas('variants', function ($vq) use ($search) {
                            $vq->where('barcode', 'like', "%{$search}%");
                        });
                });
            });

        if (!$filterByVariant) {
            if ($stockFilter === 'in' || $stockFilter === 'in_stock') {
                $query->whereRaw("{$stockExprSql} > 0", $stockExprBindings);
            } elseif ($stockFilter === 'low' || $stockFilter === 'low_stock') {
                $query->whereRaw("{$stockExprSql} > 0 AND {$stockExprSql} <= 5", array_merge($stockExprBindings, $stockExprBindings));
            } elseif ($stockFilter === 'out' || $stockFilter === 'out_of_stock') {
                $query->whereRaw("{$stockExprSql} <= 0", $stockExprBindings);
            }
        }

        if ($hasDateFilter && !$filterByVariant) {
            $sql = 'exists (select 1 from purchase_items join purchases on purchases.id = purchase_items.purchase_id
                     where purchase_items.product_id = products.id and purchases.status = ?';
            $bindings = [Purchase::STATUS_APPROVE];
            if ($fromDate) {
                $sql .= ' and date(purchases.created_at) >= ?';
                $bindings[] = $fromDate;
            }
            if ($toDate) {
                $sql .= ' and date(purchases.created_at) <= ?';
                $bindings[] = $toDate;
            }
            $sql .= ')';
            $query->whereRaw($sql, $bindings);

            $query->whereRaw("{$stockExprSql} > 0", $stockExprBindings);
        }

        $cutoff = $minAge !== null && $minAge !== '' ? now()->subDays((int) $minAge)->toDateTimeString() : null;
        if ($cutoff && !$filterByVariant) {
            $query->whereRaw(
                "({$lastPurchaseExprSql} IS NULL OR {$lastPurchaseExprSql} <= ?)",
                array_merge($lastPurchaseExprBindings, $lastPurchaseExprBindings, [$cutoff])
            );
        }

        if ($filterByVariant) {
            $matches = $this->stockInventoryMatchingVariants($query, $attributeId, $attributeValueId, $effectiveLocationId, $request, $variantBarcode);
            $variantMatches = array_filter($matches, function ($match) use ($stockFilter, $hasDateFilter, $cutoff) {
                $quantity = $match['total'];
                if (($hasDateFilter && (!$match['purchased_in_range'] || $quantity === 0))
                    || ($cutoff && $match['last_purchase_at'] && $match['last_purchase_at'] > $cutoff)) {
                    return false;
                }

                return match ($stockFilter) {
                    'in', 'in_stock' => $quantity > 0,
                    'low', 'low_stock' => $quantity > 0 && $quantity <= 5,
                    'out', 'out_of_stock' => $quantity === 0,
                    default => true,
                };
            });
            $query->whereIntegerInRaw('products.id', array_keys($variantMatches));
        }

        return $query;
    }

    private function stockInventoryMatchingVariants($productQuery, int $attributeId, int $valueId, ?int $locationId, Request $request, ?string $variantBarcode = null): array
    {
        $matches = [];
        $locationIds = $locationId ? [$locationId] : Location::where('status', 1)->pluck('id')->all();
        $candidates = (clone $productQuery)->where('products.type', 'variable')
            ->withWhereHas('variants', function ($variants) use ($attributeId, $valueId, $variantBarcode) {
                $variants->with('attributeValue.attribute')
                    ->when($variantBarcode !== null, fn ($query) => $query->where('barcode', $variantBarcode))
                    ->when($attributeId || $valueId, function ($query) use ($attributeId, $valueId) {
                        $query->whereHas('attributeValue', function ($values) use ($attributeId, $valueId) {
                            $values->when($attributeId, fn ($query) => $query->where('attribute_id', $attributeId))
                                ->when($valueId, fn ($query) => $query->whereKey($valueId))
                                ->whereHas('attribute', fn ($query) => $query->where('status', Attribute::STATUS_ACTIVE));
                        });
                    });
            })->with('category');

        $candidates->chunkById(250, function ($products) use (&$matches, $locationIds, $request, $variantBarcode) {
            $variantIds = $products->flatMap(fn ($product) => $product->variants->modelKeys())->all();
            $history = DB::table('purchase_items')
                ->join('purchases', 'purchases.id', '=', 'purchase_items.purchase_id')
                ->whereIntegerInRaw('purchase_items.product_variant_id', $variantIds)
                ->whereNull('purchase_items.deleted_at')
                ->whereNull('purchases.deleted_at')
                ->where('purchases.status', Purchase::STATUS_APPROVE);
            $lastPurchases = (clone $history)->groupBy('purchase_items.product_variant_id')
                ->selectRaw('purchase_items.product_variant_id, MAX(purchases.created_at) as last_purchase_at')
                ->pluck('last_purchase_at', 'product_variant_id');
            $purchasedInRange = [];
            if ($request->filled('from_date') || $request->filled('to_date')) {
                $purchasedInRange = $history
                    ->when($request->input('from_date'), fn ($query, $date) => $query->whereDate('purchases.created_at', '>=', $date))
                    ->when($request->input('to_date'), fn ($query, $date) => $query->whereDate('purchases.created_at', '<=', $date))
                    ->distinct()->pluck('purchase_items.product_variant_id')->flip()->all();
            }

            try {
                Product::preloadVariantStock($products);

                foreach ($products as $product) {
                    $stock = $product->getVariantStock();
                    $pairSize = $product->getPairPackSize();
                    $mrpPrice = (float) (($product->mrp ?? 0) > 0 ? $product->mrp : $product->sale_price);
                    if ($product->pair_product && $product->custom_sizes) {
                        $largestSize = collect($product->custom_sizes)->sortBy(fn ($size) => (float) ($size['size'] ?? 0))->last();
                        $mrpPrice = (float) (($largestSize['mrp'] ?? 0) > 0 ? $largestSize['mrp'] : $mrpPrice);
                    }

                    $match = [
                        'product' => $product,
                        'stock' => array_fill_keys($locationIds, 0),
                        'total' => 0,
                        'purchase_value' => 0.0,
                        'mrp_value' => 0.0,
                        'last_purchase_at' => null,
                        'purchased_in_range' => false,
                        'variants' => [],
                        'variant_barcode_search' => $variantBarcode !== null,
                    ];
                    foreach ($product->variants as $variant) {
                        $variantStock = [];
                        foreach ($locationIds as $id) {
                            $qty = max(0, (int) ($stock[$id]['variants'][$variant->id] ?? 0));
                            $variantStock[$id] = $qty;
                            $match['stock'][$id] += $qty;
                        }

                        $quantity = array_sum($variantStock);
                        $purchaseValue = round($quantity / $pairSize * (float) ($variant->purchase_price ?? $product->purchase_price), 2);
                        $mrpValue = round($quantity / $pairSize * (float) (($variant->mrp ?? 0) > 0 ? $variant->mrp : $mrpPrice), 2);
                        $lastPurchase = $lastPurchases->get($variant->id);
                        $match['total'] += $quantity;
                        $match['purchase_value'] += $purchaseValue;
                        $match['mrp_value'] += $mrpValue;
                        $match['last_purchase_at'] = max($match['last_purchase_at'], $lastPurchase);
                        $match['purchased_in_range'] = $match['purchased_in_range'] || isset($purchasedInRange[$variant->id]);
                        $match['variants'][$variant->id] = [
                            'name' => ($variant->attributeValue->attribute->name ?? '') . ': ' . ($variant->attributeValue->value ?? ''),
                            'barcode' => $variant->barcode,
                            'stock' => $variantStock,
                            'total' => $quantity,
                            'purchase_value' => $purchaseValue,
                            'mrp_value' => $mrpValue,
                            'last_purchase_at' => $lastPurchase,
                            'status' => $variant->status,
                        ];
                    }
                    $matches[$product->id] = $match;
                }
            } finally {
                Product::clearPreloadedVariantStock();
            }
        });

        return $matches;
    }

    private function stockTotalSubquery(?int $locationId): array
    {
        $sql = '(select coalesce(sum(quantity), 0) from inventories where inventories.product_id = products.id and inventories.deleted_at is null';
        $bindings = [];
        if ($locationId) {
            $sql .= ' and location_id = ?';
            $bindings[] = $locationId;
        }
        $sql .= ')';

        return [$sql, $bindings];
    }

    private function stockInventoryVariantData(Request $request, array $matches, $locations, int $recordsTotal)
    {
        $orderIndex = $request->input('order.0.column');
        $column = $request->input("columns.{$orderIndex}.name");
        $descending = strtolower($request->input('order.0.dir', 'asc')) === 'desc';
        $sortBy = $request->input('sort_by');
        $field = match ($column) {
            'name', 'barcode', 'category', 'purchase_value', 'mrp_value' => $column,
            'total_qty' => 'total',
            default => 'last_purchase_at',
        };
        $nullsFirst = false;
        if ($column === 'age') {
            $descending = !$descending;
        } elseif ($field === 'last_purchase_at' && $column !== 'last_purchase') {
            $nullsFirst = $sortBy === 'age_desc';
            $descending = $sortBy === 'age_asc' || (!$nullsFirst && !$request->filled('from_date') && !$request->filled('to_date'));
        }

        $sortValue = fn ($match) => match ($field) {
            'name', 'barcode' => strtolower((string) $match['product']->{$field}),
            'category' => strtolower((string) $match['product']->category?->name),
            default => $match[$field],
        };
        $ordered = collect($matches)->sort(function ($left, $right) use ($sortValue, $descending, $nullsFirst) {
            $a = $sortValue($left);
            $b = $sortValue($right);
            if (($a === null) !== ($b === null)) {
                return ($a === null) === $nullsFirst ? -1 : 1;
            }

            return ($descending ? $b <=> $a : $a <=> $b) ?: ($left['product']->id <=> $right['product']->id);
        });
        $start = max(0, $request->integer('start'));
        $length = $request->integer('length', 25);
        $page = $ordered->slice($start, $length > 0 ? $length : 25);
        (new \Illuminate\Database\Eloquent\Collection($page->pluck('product')->all()))->loadMissing('primaryImage');
        $data = [];
        foreach ($page as $match) {
            $product = $match['product'];
            if ($match['variant_barcode_search']) {
                $variant = reset($match['variants']);
                $data[] = $this->stockInventoryProductRow($product, $locations, $variant, [], ++$start, true);
                continue;
            }
            $variants = [];
            foreach ($match['variants'] as $variant) {
                $variants[] = $this->stockInventoryVariantRow($product, $locations, $variant, count($variants) + 1);
            }
            $data[] = $this->stockInventoryProductRow($product, $locations, $match, $variants, ++$start);
        }

        return response()->json([
            'draw' => $request->integer('draw', 1),
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => count($matches),
            'data' => $data,
        ]);
    }

    private function lastPurchaseSubquery(): array
    {
        $sql = '(select max(purchases.created_at) from purchase_items
                 join purchases on purchases.id = purchase_items.purchase_id
                 where purchase_items.product_id = products.id and purchases.status = ?)';

        return [$sql, [Purchase::STATUS_APPROVE]];
    }

    private function stockInventoryBuildAgeInfo(?string $lastPurchaseAt): array
    {
        if (!$lastPurchaseAt) {
            return [
                'last_purchase_date' => null,
                'last_purchase_display' => '-',
                'age_days' => null,
                'age_display' => 'No Purchase History',
                'age_sort' => PHP_INT_MAX,
            ];
        }

        $lastPurchase = \Carbon\Carbon::parse($lastPurchaseAt);
        $ageDays = (int) floor($lastPurchase->diffInDays(now()));

        return [
            'last_purchase_date' => $lastPurchase->toDateString(),
            'last_purchase_display' => $lastPurchase->format('d-M-Y'),
            'age_days' => $ageDays,
            'age_display' => $ageDays . ' Days',
            'age_sort' => $ageDays,
        ];
    }

    public function stockInventoryData(Request $request)
    {
        $this->authorize('view stock inventory reports');

        $user = auth()->user();
        $isRestricted = $user->location_id && !$user->hasRole('super-admin');
        $locationId = $isRestricted ? $user->location_id : ($request->input('location_id') ? (int) $request->input('location_id') : null);

        $locations = $isRestricted
            ? Location::where('id', $user->location_id)->get()
            : Location::where('status', 1)->orderBy('name')->get();

        $recordsTotal = Product::count();

        $variantMatches = null;
        $query = $this->stockInventoryFilteredQuery($request, $locationId, $variantMatches);
        if ($variantMatches !== null) {
            return $this->stockInventoryVariantData($request, $variantMatches, $locations, $recordsTotal);
        }

        $recordsFiltered = (clone $query)->count();

        [$stockExprSql, $stockExprBindings] = $this->stockTotalSubquery($locationId);
        [$lastPurchaseExprSql, $lastPurchaseExprBindings] = $this->lastPurchaseSubquery();
        $sortBy = $request->input('sort_by');
        $hasDateFilter = $request->input('from_date') || $request->input('to_date');

        $orderColumnIndex = $request->input('order.0.column');
        $orderDir = strtoupper($request->input('order.0.dir', 'ASC')) === 'DESC' ? 'DESC' : 'ASC';
        $columnName = $request->input("columns.{$orderColumnIndex}.name");

        if ($columnName === 'name') {
            $query->orderBy('name', $orderDir);
        } elseif ($columnName === 'barcode') {
            $query->orderBy('barcode', $orderDir);
        } elseif ($columnName === 'category') {
            $query->leftJoin('categories as cat', 'products.category_id', '=', 'cat.id')
                  ->select('products.*')
                  ->orderBy('cat.name', $orderDir);
        } elseif ($columnName === 'total_qty') {
            $query->orderByRaw("{$stockExprSql} {$orderDir}", $stockExprBindings);
        } elseif ($columnName === 'purchase_value') {
            $query->orderByRaw("({$stockExprSql} * COALESCE((SELECT pi.purchase_price FROM purchase_items pi WHERE pi.product_id = products.id AND pi.deleted_at IS NULL ORDER BY pi.id ASC LIMIT 1), (SELECT pbi.purchase_price FROM purchase_bill_items pbi WHERE pbi.product_id = products.id AND pbi.deleted_at IS NULL ORDER BY pbi.id ASC LIMIT 1), products.purchase_price, 0)) {$orderDir}", $stockExprBindings);
        } elseif ($columnName === 'mrp_value') {
            $query->orderByRaw("({$stockExprSql} * COALESCE(NULLIF(products.mrp, 0), products.sale_price)) {$orderDir}", $stockExprBindings);
        } elseif ($columnName === 'last_purchase') {
            $query->orderByRaw("({$lastPurchaseExprSql}) IS NULL ASC, ({$lastPurchaseExprSql}) {$orderDir}",
                array_merge($lastPurchaseExprBindings, $lastPurchaseExprBindings));
        } elseif ($columnName === 'age') {
            $ageDir = $orderDir === 'ASC' ? 'DESC' : 'ASC';
            $query->orderByRaw("({$lastPurchaseExprSql}) IS NULL ASC, ({$lastPurchaseExprSql}) {$ageDir}",
                array_merge($lastPurchaseExprBindings, $lastPurchaseExprBindings));
        } else if ($sortBy === 'age_desc') {
            $query->orderByRaw("({$lastPurchaseExprSql}) IS NULL DESC, ({$lastPurchaseExprSql}) ASC",
                array_merge($lastPurchaseExprBindings, $lastPurchaseExprBindings));
        } elseif ($sortBy === 'age_asc') {
            $query->orderByRaw("({$lastPurchaseExprSql}) IS NULL ASC, ({$lastPurchaseExprSql}) DESC",
                array_merge($lastPurchaseExprBindings, $lastPurchaseExprBindings));
        } else {
            $direction = $hasDateFilter ? 'ASC' : 'DESC';
            $query->orderByRaw("({$lastPurchaseExprSql}) IS NULL ASC, ({$lastPurchaseExprSql}) {$direction}",
                array_merge($lastPurchaseExprBindings, $lastPurchaseExprBindings));
        }

        $start = (int) $request->input('start', 0);
        $length = (int) $request->input('length', 25);
        if ($length <= 0) {
            $length = 25;
        }

        $products = $query
            ->with(['category', 'primaryImage', 'inventories', 'variants.attributeValue.attribute'])
            ->skip($start)
            ->take($length)
            ->get();

        Product::preloadVariantStock($products);

        $productIds = $products->pluck('id');
        $lastPurchaseRows = DB::table('purchase_items')
            ->join('purchases', 'purchases.id', '=', 'purchase_items.purchase_id')
            ->whereIn('purchase_items.product_id', $productIds)
            ->where('purchases.status', Purchase::STATUS_APPROVE)
            ->groupBy('purchase_items.product_id', 'purchase_items.product_variant_id')
            ->select('purchase_items.product_id', 'purchase_items.product_variant_id', DB::raw('MAX(purchases.created_at) as last_purchase_at'))
            ->get();

        $variantLastPurchase = [];
        $productLastPurchase = [];
        foreach ($lastPurchaseRows as $row) {
            $variantKey = $row->product_id . ':' . ($row->product_variant_id ?? 0);
            $variantLastPurchase[$variantKey] = $row->last_purchase_at;
            if (!isset($productLastPurchase[$row->product_id]) || $row->last_purchase_at > $productLastPurchase[$row->product_id]) {
                $productLastPurchase[$row->product_id] = $row->last_purchase_at;
            }
        }

        $productIds = $products->pluck('id');

        $transferPriceMap = DB::table('purchase_bill_items')
            ->join('purchase_bills', 'purchase_bills.id', '=', 'purchase_bill_items.purchase_bill_id')
            ->whereIn('purchase_bill_items.product_id', $productIds)
            ->whereNull('purchase_bill_items.deleted_at')
            ->whereNull('purchase_bills.deleted_at')
            ->where('purchase_bills.status', 2)
            ->when($locationId, fn($q) => $q->where('purchase_bills.to_location_id', $locationId))
            ->select('purchase_bill_items.product_id', 'purchase_bill_items.purchase_price', 'purchase_bill_items.mrp')
            ->orderBy('purchase_bill_items.id', 'asc')
            ->get()
            ->groupBy('product_id');

        $purchasePriceMap = DB::table('purchase_items')
            ->join('purchases', 'purchases.id', '=', 'purchase_items.purchase_id')
            ->leftJoin('products', 'products.id', '=', 'purchase_items.product_id')
            ->whereIn('purchase_items.product_id', $productIds)
            ->whereNull('purchase_items.deleted_at')
            ->whereNull('purchases.deleted_at')
            ->where('purchases.status', 2)
            ->select('purchase_items.product_id', 'purchase_items.purchase_price')
            ->orderBy('purchase_items.id', 'asc')
            ->get()
            ->groupBy('product_id');

        $data = [];
        $index = $start + 1;

        foreach ($products as $product) {
            $pItem = $purchasePriceMap->get($product->id, collect())->first();
            $tItem = $transferPriceMap->get($product->id, collect())->first();

            $unitPurchPrice = 0.0;
            if ($locationId && $tItem && (float)$tItem->purchase_price > 0) {
                $unitPurchPrice = (float) $tItem->purchase_price;
            } elseif ($pItem && (float)$pItem->purchase_price > 0) {
                $unitPurchPrice = (float) $pItem->purchase_price;
            } elseif ($tItem && (float)$tItem->purchase_price > 0) {
                $unitPurchPrice = (float) $tItem->purchase_price;
            } else {
                $unitPurchPrice = (float) ($product->purchase_price ?? 0);
            }

            $purchasePrice = $unitPurchPrice;
            $salePrice = (float) $product->sale_price;
            $sizes = collect($product->custom_sizes ?? [])->pluck('size')->map(fn($s) => (float) $s)->filter(fn($s) => $s > 0);
            $pairSize = ($product->pair_product && $sizes->count() > 0) ? (float) $sizes->max() : 1.0;
            if ($pairSize <= 0)
                $pairSize = 1.0;

            $mrpPrice = (float) (($product->mrp ?? 0) > 0 ? $product->mrp : $product->sale_price);
            if ($product->pair_product && !empty($product->custom_sizes)) {
                $maxSizeRow = collect($product->custom_sizes)->sortBy(fn($s) => (float)($s['size'] ?? 0))->last();
                if ($maxSizeRow && isset($maxSizeRow['mrp']) && (float)$maxSizeRow['mrp'] > 0) {
                    $mrpPrice = (float) $maxSizeRow['mrp'];
                }
            }

            $variantsData = [];

            if ($product->type === 'variable') {
                $variantStock = $product->getVariantStock();

                $parentLocStock = [];
                $hasVariantStock = false;
                $targetLocations = $locationId ? $locations->where('id', $locationId) : $locations;
                foreach ($targetLocations as $location) {
                    $locVariantSum = array_sum($variantStock[$location->id]['variants'] ?? []);
                    $locParent = (int) ($variantStock[$location->id]['parent'] ?? 0);
                    if ($locVariantSum > 0) {
                        $hasVariantStock = true;
                        $parentLocStock[$location->id] = $locVariantSum;
                    } else {
                        $parentLocStock[$location->id] = max(0, $locParent);
                    }
                }
                $parentTotal = array_sum($parentLocStock);

                if ($parentTotal <= 0) {
                    foreach ($targetLocations as $location) {
                        $inventory = $product->inventories->firstWhere('location_id', $location->id);
                        $parentLocStock[$location->id] = $inventory ? (int) $inventory->quantity : 0;
                    }
                    $parentTotal = array_sum($parentLocStock);
                    $hasVariantStock = false;
                }

                if ($hasVariantStock) {
                    $parentPurchaseVal = 0.0;
                    $parentMrpVal = 0.0;
                } else {
                    $effectiveTotal = $product->pair_product ? ($parentTotal / $pairSize) : (float) $parentTotal;
                    $parentPurchaseVal = $effectiveTotal * $purchasePrice;
                    $parentMrpVal = $effectiveTotal * $mrpPrice;
                }

                foreach ($product->variants as $v) {
                    $vLocStock = [];
                    foreach ($locations as $location) {
                        $vLocStock[$location->id] = max(0, (int) ($variantStock[$location->id]['variants'][$v->id] ?? 0));
                    }
                    $attrName = $v->attributeValue->attribute->name ?? '';
                    $valName = $v->attributeValue->value ?? '';
                    $vTotal = array_sum($vLocStock);
                    $vPrice = (float) ($v->purchase_price ?? $purchasePrice);
                    $vMrp = (float) (($v->mrp ?? 0) > 0 ? $v->mrp : $mrpPrice);
                    $vEffectiveQty = $product->pair_product ? ($vTotal / $pairSize) : (float) $vTotal;
                    $vPurchVal = $vEffectiveQty * $vPrice;
                    $vMrpVal = $vEffectiveQty * $vMrp;

                    if ($hasVariantStock) {
                        $parentPurchaseVal += $vPurchVal;
                        $parentMrpVal += $vMrpVal;
                    }

                    $variantKey = $product->id . ':' . $v->id;
                    $variantsData[] = $this->stockInventoryVariantRow($product, $locations, [
                        'name' => "{$attrName}: {$valName}",
                        'barcode' => $v->barcode,
                        'stock' => $vLocStock,
                        'total' => $vTotal,
                        'purchase_value' => $vPurchVal,
                        'mrp_value' => $vMrpVal,
                        'last_purchase_at' => $variantLastPurchase[$variantKey] ?? null,
                    ], count($variantsData) + 1);
                }

                $totalStock = $parentTotal;
                $purchaseValue = $parentPurchaseVal;
                $mrpValue = $parentMrpVal;
            } else {
                $stock = [];
                $targetLocations = $locationId ? $locations->where('id', $locationId) : $locations;
                foreach ($targetLocations as $location) {
                    $inventory = $product->inventories->firstWhere('location_id', $location->id);
                    $stock[$location->id] = $inventory ? $inventory->quantity : 0;
                }
                $totalStock = array_sum($stock);
                $effectiveQty = $product->pair_product ? ($totalStock / $pairSize) : (float) $totalStock;
                
                $remQty = $effectiveQty;

                $pTransfers = DB::table('purchase_bill_items')
                    ->join('purchase_bills', 'purchase_bills.id', '=', 'purchase_bill_items.purchase_bill_id')
                    ->where('purchase_bill_items.product_id', $product->id)
                    ->whereNull('purchase_bill_items.deleted_at')
                    ->whereNull('purchase_bills.deleted_at')
                    ->where('purchase_bills.status', 2)
                    ->when($locationId, fn($q) => $q->where('purchase_bills.to_location_id', $locationId))
                    ->select('purchase_bill_items.id', 'purchase_bill_items.product_variant_id', 'purchase_bill_items.quantity', 'purchase_bill_items.purchase_price', 'purchase_bill_items.custom_size_value', 'purchase_bill_items.pair_type', 'purchase_bills.created_at')
                    ->get();

                $pAllocations = DB::table('purchase_allocations')
                    ->join('purchase_items', 'purchase_items.id', '=', 'purchase_allocations.purchase_item_id')
                    ->join('purchases', 'purchases.id', '=', 'purchase_items.purchase_id')
                    ->where('purchase_items.product_id', $product->id)
                    ->whereNull('purchase_items.deleted_at')
                    ->whereNull('purchases.deleted_at')
                    ->where('purchases.status', 2)
                    ->when($locationId, fn($q) => $q->where('purchase_allocations.location_id', $locationId))
                    ->select('purchase_items.id', 'purchase_allocations.quantity', 'purchase_items.purchase_price', 'purchases.created_at')
                    ->get();

                $pAllBatches = $pTransfers->concat($pAllocations)->sortBy('created_at')->values();

                $pTransferredOut = DB::table('purchase_bill_items')
                    ->join('purchase_bills', 'purchase_bills.id', '=', 'purchase_bill_items.purchase_bill_id')
                    ->where('purchase_bill_items.product_id', $product->id)
                    ->whereNull('purchase_bill_items.deleted_at')
                    ->whereNull('purchase_bills.deleted_at')
                    ->where('purchase_bills.status', 2)
                    ->when($locationId, fn($q) => $q->where('purchase_bills.from_location_id', $locationId))
                    ->select('purchase_bill_items.id', 'purchase_bill_items.product_variant_id', 'purchase_bill_items.quantity', 'purchase_bill_items.purchase_price', 'purchase_bill_items.custom_size_value', 'purchase_bill_items.pair_type')
                    ->get();

                $pSoldItems = DB::table('order_items')
                    ->join('orders', 'orders.id', '=', 'order_items.order_id')
                    ->where('order_items.product_id', $product->id)
                    ->whereNull('order_items.deleted_at')
                    ->whereNull('orders.deleted_at')
                    ->where('orders.order_type', 'sale')
                    ->whereIn('orders.status', [Order::STATUS_APPROVE, Order::STATUS_SHIPPED, Order::STATUS_OUT_FOR_DELIVERY, Order::STATUS_DELIVERED])
                    ->when($locationId, fn($q) => $q->where('orders.location_id', $locationId))
                    ->select('order_items.id', 'order_items.quantity', 'order_items.purchase_price')
                    ->orderBy('orders.id', 'asc')
                    ->get();

                $pAllOutward = $pSoldItems->concat($pTransferredOut);

                $batches = [];
                foreach ($pAllBatches as $t) {
                    $unitP = (isset($t->custom_size_value) || isset($t->pair_type))
                        ? $this->resolveItemPurchasePrice($product, $t)
                        : (float)$t->purchase_price;
                    $batches[] = [
                        'id'    => $t->id,
                        'price' => $unitP,
                        'qty'   => (float)$t->quantity,
                    ];
                }

                foreach ($pAllOutward as $sale) {
                    $sQty = (float)$sale->quantity;
                    $sPrice = (float)$sale->purchase_price;

                    $matchedIndex = null;
                    if ($sPrice > 0 && $sQty > 0) {
                        $unitP = $sPrice / $sQty;
                        foreach ($batches as $idx => $bData) {
                            if ($bData['qty'] > 0 && abs($bData['price'] - $unitP) < 0.01) {
                                $matchedIndex = $idx;
                                break;
                            }
                        }
                    }

                    if ($matchedIndex !== null) {
                        $take = min($sQty, $batches[$matchedIndex]['qty']);
                        $batches[$matchedIndex]['qty'] -= $take;
                        $sQty -= $take;
                    }

                    if ($sQty > 0) {
                        foreach ($batches as &$bData) {
                            if ($bData['qty'] <= 0) continue;
                            $take = min($sQty, $bData['qty']);
                            $bData['qty'] -= $take;
                            $sQty -= $take;
                            if ($sQty <= 0) break;
                        }
                    }
                }

                $rowPurchVal = 0.0;
                $remNeed = $remQty;

                $reversedBatches = array_reverse($batches);
                foreach ($reversedBatches as $bData) {
                    if ($remNeed <= 0) break;
                    if ($bData['qty'] <= 0) continue;
                    $take = min($remNeed, $bData['qty']);
                    $rowPurchVal += $take * $bData['price'];
                    $remNeed -= $take;
                }

                if ($remNeed > 0) {
                    $pPurchases = DB::table('purchase_items')
                        ->join('purchases', 'purchases.id', '=', 'purchase_items.purchase_id')
                        ->where('purchase_items.product_id', $product->id)
                        ->whereNull('purchase_items.deleted_at')
                        ->whereNull('purchases.deleted_at')
                        ->where('purchases.status', 2)
                        ->select('purchase_items.quantity', 'purchase_items.purchase_price')
                        ->orderBy('purchase_items.id', 'desc')
                        ->get();

                    foreach ($pPurchases as $p) {
                        if ($remNeed <= 0) break;
                        $take = min($remNeed, (float)$p->quantity);
                        $rowPurchVal += $take * (float)$p->purchase_price;
                        $remNeed -= $take;
                    }
                }

                if ($remNeed > 0 && (float)($product->purchase_price ?? 0) > 0) {
                    $rowPurchVal += $remNeed * (float) $product->purchase_price;
                }

                $purchaseValue = $rowPurchVal;
                $mrpValue = $effectiveQty * $mrpPrice;
                $parentLocStock = $stock;
            }

            $data[] = $this->stockInventoryProductRow($product, $locations, [
                'stock' => $parentLocStock,
                'total' => $totalStock,
                'purchase_value' => $purchaseValue,
                'mrp_value' => $mrpValue,
                'last_purchase_at' => $productLastPurchase[$product->id] ?? null,
            ], $variantsData, $index++);
        }

        return response()->json([
            'draw' => (int) $request->input('draw', 1),
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'data' => $data,
        ]);
    }

    private function stockInventoryAgeBadge(array $ageInfo): string
    {
        if (is_null($ageInfo['age_days'])) {
            return '<span class="badge bg-label-secondary">' . $ageInfo['age_display'] . '</span>';
        }
        if ($ageInfo['age_days'] >= 180) {
            return '<span class="badge bg-label-danger">' . $ageInfo['age_display'] . '</span>';
        }
        if ($ageInfo['age_days'] >= 90) {
            return '<span class="badge bg-label-warning">' . $ageInfo['age_display'] . '</span>';
        }
        return '<span class="badge bg-label-success">' . $ageInfo['age_display'] . '</span>';
    }

    private function stockInventoryProductRow(Product $product, $locations, array $stock, array $variants, int $index, bool $displayVariant = false): array
    {
        $displayName = $displayVariant ? $product->name . ' (' . $stock['name'] . ')' : $product->name;
        $name = '<div class="d-flex align-items-center">';
        $name .= $variants
            ? '<button type="button" class="btn btn-icon btn-sm variant-toggle me-2" data-product-id="' . $product->id . '" aria-expanded="false"><i class="ti ti-chevron-right"></i></button>'
            : '<span class="me-2" style="width: 24px;"></span>';
        $name .= '<img src="' . $product->primary_image_url . '" alt="' . e($product->name) . '" class="rounded me-2 product-thumbnail" style="width: 32px; height: 32px; object-fit: cover;">';
        $name .= '<a href="' . route('admin.products.show', $product->id) . '" class="fw-semibold">' . e($displayName) . '</a></div>';
        $row = $this->stockInventoryVariantRow($product, $locations, ['name' => $name] + $stock, $index);
        $row['id'] = $product->id;
        $row['barcode'] = '<code>' . e($displayVariant ? $stock['barcode'] : $product->barcode) . '</code>';
        $row['category'] = '<span class="badge bg-label-primary">' . e($product->category->name ?? '-') . '</span>';
        $row['variants'] = $variants;
        $row['has_variants'] = count($variants) > 0;

        return $row;
    }

    private function stockInventoryVariantRow(Product $product, $locations, array $stock, int $index): array
    {
        $ageInfo = $this->stockInventoryBuildAgeInfo($stock['last_purchase_at']);
        $locBadges = '';
        foreach ($locations as $location) {
            $qty = $stock['stock'][$location->id] ?? 0;
            $locBadges .= '<td class="text-center"><span class="badge ' . ($qty > 5 ? 'bg-label-success' : ($qty > 0 ? 'bg-label-warning' : 'bg-label-secondary')) . '">' . $product->formatStockDisplay($qty) . '</span></td>';
        }
        $total = $stock['total'];

        return [
            'index' => $index,
            'name' => $stock['name'],
            'barcode' => $stock['barcode'] ?? null,
            'last_purchase_display' => $ageInfo['last_purchase_display'],
            'loc_badges' => $locBadges,
            'total_badge' => '<span class="badge ' . ($total > 5 ? 'bg-label-success' : ($total > 0 ? 'bg-label-warning' : 'bg-label-danger')) . ' fw-bold">' . $product->formatStockDisplay($total) . '</span>',
            'purchase_value' => format_price($stock['purchase_value']),
            'mrp_value' => format_price($stock['mrp_value']),
            'age_badge' => $this->stockInventoryAgeBadge($ageInfo),
        ];
    }

    public function stockInventoryTotals(Request $request)
    {
        $this->authorize('view stock inventory reports');

        $user = auth()->user();
        $isRestricted = $user->location_id && !$user->hasRole('super-admin');
        $locationId = $isRestricted ? $user->location_id : ($request->input('location_id') ? (int) $request->input('location_id') : null);

        $locations = $isRestricted
            ? Location::where('id', $user->location_id)->get()
            : Location::where('status', 1)->orderBy('name')->get();

        $variantMatches = null;
        $filteredQuery = $this->stockInventoryFilteredQuery($request, $locationId, $variantMatches);
        if ($variantMatches !== null) {
            $totals = $this->stockInventoryVariantTotals($variantMatches, $locations);
            $movements = $this->stockInventoryVariantMovements($variantMatches, $locations, $locationId);
            $byStock = collect($variantMatches)->sortByDesc('total');

            return response()->json([
                'location_totals' => $totals['location_totals'],
                'qty_total' => $totals['qty_total'],
                'purchase_total' => format_price($totals['purchase_total']),
                'mrp_total' => format_price($totals['mrp_total']),
                'product_count' => number_format(count($variantMatches)),
                'soldout_count' => number_format($byStock->where('total', 0)->count()),
                'low_stock_count' => $byStock->where('total', '>', 0)->where('total', '<=', 5)->count(),
                'location_chart_data' => $locations->map(fn ($location) => [
                    'name' => $location->name,
                    'stock' => $totals['location_stock'][$location->id],
                ])->all(),
                'stacked_chart_data' => $byStock->take(10)->map(fn ($match) => [
                    'name' => $match['product']->name,
                ] + $match['stock'])->values()->all(),
            ] + array_map('format_price', $movements));
        }

        $totals = $this->computeStockTotals($filteredQuery, $locations, $locationId);

        $filteredIds = (clone $filteredQuery)->pluck('id');
        $productCount = $filteredIds->count();

        $lowStockCount = Inventory::whereIn('product_id', $filteredIds)
            ->when($locationId, fn($q) => $q->where('location_id', $locationId))
            ->select('product_id', DB::raw('SUM(quantity) as total'))
            ->groupBy('product_id')
            ->havingRaw('SUM(quantity) > 0 AND SUM(quantity) <= 5')
            ->get()
            ->count();

        $soldoutCount = Product::whereIn('id', $filteredIds)
            ->whereDoesntHave('inventories', function ($q) use ($locationId) {
                $q->where('quantity', '>', 0);
                if ($locationId) {
                    $q->where('location_id', $locationId);
                }
            })
            ->count();

        $locationChartData = [];
        foreach ($locations as $location) {
            $locationChartData[] = [
                'name' => $location->name,
                'stock' => (int) Inventory::whereIn('product_id', $filteredIds)
                    ->where('location_id', $location->id)
                    ->sum('quantity'),
            ];
        }

        $top10Products = Product::select('products.id', 'products.name', DB::raw('COALESCE(SUM(inventories.quantity), 0) as stock'))
            ->leftJoin('inventories', 'products.id', '=', 'inventories.product_id')
            ->whereIn('products.id', $filteredIds)
            ->when($locationId, fn($q) => $q->where('inventories.location_id', $locationId))
            ->groupBy('products.id', 'products.name')
            ->orderByDesc('stock')
            ->take(10)
            ->get();

        $top10Breakdown = Inventory::whereIn('product_id', $top10Products->pluck('id'))
            ->when($locationId, fn($q) => $q->where('location_id', $locationId))
            ->get()
            ->groupBy('product_id');

        $stackedChartData = [];
        foreach ($top10Products as $p) {
            $row = ['name' => $p->name];
            $productInv = $top10Breakdown->get($p->id, collect());
            foreach ($locations as $location) {
                $row[$location->id] = (int) $productInv->where('location_id', $location->id)->sum('quantity');
            }
            $stackedChartData[] = $row;
        }

        return response()->json([
            'location_totals' => $totals['location_totals'],
            'qty_total' => $totals['qty_total'],
            'purchase_total' => format_price($totals['purchase_total']),
            'mrp_total' => format_price($totals['mrp_total']),
            'direct_purchase_total' => format_price($totals['direct_purchase_total'] ?? 0),
            'transfer_in_total' => format_price($totals['transfer_in_total'] ?? 0),
            'inward_total' => format_price($totals['inward_total'] ?? 0),
            'return_total' => format_price($totals['return_total'] ?? 0),
            'sales_cost_total' => format_price($totals['sales_cost_total'] ?? 0),
            'product_count' => number_format($productCount),
            'soldout_count' => number_format($soldoutCount),
            'low_stock_count' => $lowStockCount,
            'location_chart_data' => $locationChartData,
            'stacked_chart_data' => $stackedChartData,
        ]);
    }

    private function stockInventoryVariantTotals(array $matches, $locations): array
    {
        $locationStock = array_fill_keys($locations->modelKeys(), 0);
        $pairs = $loose = $locationStock + ['total' => 0];
        $purchaseValue = $mrpValue = 0.0;
        foreach ($matches as $match) {
            $product = $match['product'];
            $pairSize = $product->getPairPackSize();
            $stock = array_intersect_key($match['stock'], $locationStock);
            foreach ($stock as $id => $quantity) {
                $locationStock[$id] += $quantity;
            }
            foreach ($stock + ['total' => $match['total']] as $id => $quantity) {
                if ($product->pair_product) {
                    $pairs[$id] += (int) floor($quantity / $pairSize);
                    $loose[$id] += (int) ($quantity % $pairSize);
                } else {
                    $loose[$id] += $quantity;
                }
            }
            $purchaseValue += $match['purchase_value'];
            $mrpValue += $match['mrp_value'];
        }

        $locationTotals = [];
        foreach ($locations as $location) {
            $locationTotals[$location->id] = $this->formatStockReportQuantity($pairs[$location->id], $loose[$location->id]);
        }

        return [
            'location_totals' => $locationTotals,
            'qty_total' => $this->formatStockReportQuantity($pairs['total'], $loose['total']),
            'purchase_total' => $purchaseValue,
            'mrp_total' => $mrpValue,
            'location_stock' => $locationStock,
        ];
    }

    private function formatStockReportQuantity(int $pairs, int $pcs): string
    {
        $parts = [];
        if ($pairs > 0) {
            $parts[] = number_format($pairs) . ' Pair' . ($pairs > 1 ? 's' : '');
        }
        if ($pcs > 0 || count($parts) === 0) {
            $parts[] = number_format($pcs) . ' Pcs';
        }

        return implode('<br>', $parts);
    }

    private function stockInventoryVariantMovements(array $matches, $locations, ?int $locationId): array
    {
        $variantIds = array_merge(...array_map(fn ($match) => array_keys($match['variants']), array_values($matches)));
        $locationIds = $locationId ? [$locationId] : $locations->modelKeys();

        $purchases = DB::table('purchase_items')
            ->join('purchases', 'purchases.id', '=', 'purchase_items.purchase_id')
            ->whereIntegerInRaw('purchase_items.product_variant_id', $variantIds)
            ->whereNull('purchase_items.deleted_at')
            ->whereNull('purchases.deleted_at')
            ->where('purchases.status', Purchase::STATUS_APPROVE);
        $direct = $locationId
            ? $purchases->join('purchase_allocations', 'purchase_items.id', '=', 'purchase_allocations.purchase_item_id')
                ->where('purchase_allocations.location_id', $locationId)
                ->sum(DB::raw('purchase_allocations.quantity * purchase_items.purchase_price'))
            : $purchases->sum(DB::raw('purchase_items.quantity * purchase_items.purchase_price'));

        $transfers = DB::table('purchase_bill_items')
            ->join('purchase_bills', 'purchase_bills.id', '=', 'purchase_bill_items.purchase_bill_id')
            ->whereIntegerInRaw('purchase_bill_items.product_variant_id', $variantIds)
            ->whereNull('purchase_bill_items.deleted_at')
            ->whereNull('purchase_bills.deleted_at')
            ->where('purchase_bills.status', PurchaseBill::STATUS_ACCEPTED)
            ->where(function ($query) use ($locationIds) {
                $query->whereIntegerInRaw('purchase_bills.to_location_id', $locationIds)
                    ->orWhereIntegerInRaw('purchase_bills.from_location_id', $locationIds);
            })
            ->get(['purchase_bill_items.*', 'purchase_bills.to_location_id', 'purchase_bills.from_location_id']);
        $transferIn = $transferOut = 0.0;
        foreach ($transfers as $transfer) {
            $product = $matches[$transfer->product_id]['product'] ?? null;
            $value = (float) $transfer->quantity * $this->resolveItemPurchasePrice($product, $transfer);
            if (in_array($transfer->to_location_id, $locationIds)) {
                $transferIn += $value;
            }
            if (in_array($transfer->from_location_id, $locationIds)) {
                $transferOut += $value;
            }
        }

        $sales = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereIntegerInRaw('order_items.product_variant_id', $variantIds)
            ->whereIntegerInRaw('orders.location_id', $locationIds)
            ->whereNull('order_items.deleted_at')
            ->whereNull('orders.deleted_at')
            ->where('orders.order_type', 'sale')
            ->whereIn('orders.status', [Order::STATUS_APPROVE, Order::STATUS_SHIPPED, Order::STATUS_OUT_FOR_DELIVERY, Order::STATUS_DELIVERED])
            ->sum('order_items.purchase_price');

        return [
            'direct_purchase_total' => (float) $direct,
            'transfer_in_total' => $transferIn,
            'inward_total' => (float) $direct + $transferIn,
            'return_total' => $transferOut,
            'sales_cost_total' => (float) $sales,
        ];
    }

    /**
     * Aggregates pair/pcs + purchase/MRP value totals (overall and per-location) for a
     * product query, using a plain inventories-table sum per product (not the ledger-aware
     * getVariantStock()) — an approximation for variable products with parent/variant stock
     * desync, accepted so this can run over the full (often 1000+) catalog on every filter
     * change without recomputing each product's purchase/sale/transfer ledger.
     */
    public static function calculateStockTotalsForDashboard(?int $locationId = null): array
    {
        $locations = $locationId
            ? Location::where('id', $locationId)->get()
            : Location::where('status', 1)->orderBy('name')->get();

        $productQuery = Product::query();
        $controller = app(self::class);
        return $controller->computeStockTotals($productQuery, $locations, $locationId);
    }

    private function resolveItemPurchasePrice($product, $item): float
    {
        $basePrice = (float) ($item->purchase_price ?? 0);
        if ($basePrice <= 0 && !empty($item->product_variant_id)) {
            $variant = ($product && isset($product->variants)) ? $product->variants->firstWhere('id', $item->product_variant_id) : null;
            $basePrice = (float) ($variant->purchase_price ?? 0);
        }
        if ($basePrice <= 0) {
            $basePrice = (float) ($product->purchase_price ?? 0);
        }

        if (!$product || empty($product->pair_product)) {
            return $basePrice;
        }

        $selectedSize = (float) ($item->custom_size_value ?? 0);

        $variant = (!empty($item->product_variant_id) && $product && isset($product->variants))
            ? $product->variants->firstWhere('id', $item->product_variant_id)
            : null;
        $sizes = ($variant && !empty($variant->custom_sizes))
            ? $variant->custom_sizes
            : ($product->custom_sizes ?? []);

        $sizesCollection = collect($sizes)->pluck('size')->map(fn($s) => (float)$s)->filter(fn($s) => $s > 0);
        $maxSize = $sizesCollection->count() > 0 ? (float)$sizesCollection->max() : ($product ? (float)$product->getPairPackSize() : 2.0);

        if ($maxSize <= 0) {
            $maxSize = 2.0;
        }

        if ($selectedSize <= 0) {
            if (($item->pair_type ?? '') === 'single') {
                $selectedSize = 1.0;
            } else {
                return $basePrice;
            }
        }

        return (float) ($basePrice * ($selectedSize / $maxSize));
    }

    private function computeStockTotals($productQuery, $locations, ?int $locationId): array
    {
        $products = $productQuery
            ->with('variants')
            ->select('id', 'name', 'barcode', 'type', 'pair_product', 'custom_sizes', 'purchase_price', 'sale_price', 'mrp')
            ->get();

        $purchasesQuery = Purchase::where('status', Purchase::STATUS_APPROVE);
        if ($locationId) {
            $allowedPurchaseIds = DB::table('purchase_allocations')
                ->join('purchase_items', 'purchase_items.id', '=', 'purchase_allocations.purchase_item_id')
                ->where('purchase_allocations.location_id', $locationId)
                ->pluck('purchase_items.purchase_id')
                ->unique();
            $purchasesQuery->whereIn('id', $allowedPurchaseIds);
        }
        $exactDirectPurchaseTotal = (float) $purchasesQuery->sum('total_amount');

        $productIds = $products->pluck('id');

        $invByProduct = Inventory::whereIn('product_id', $productIds)
            ->when($locationId, fn($q) => $q->where('location_id', $locationId))
            ->get()
            ->groupBy('product_id');

        $transfersGrouped = DB::table('purchase_bill_items')
            ->join('purchase_bills', 'purchase_bills.id', '=', 'purchase_bill_items.purchase_bill_id')
            ->whereIn('purchase_bill_items.product_id', $productIds)
            ->whereNull('purchase_bill_items.deleted_at')
            ->whereNull('purchase_bills.deleted_at')
            ->where('purchase_bills.status', 2)
            ->when($locationId, fn($q) => $q->where('purchase_bills.to_location_id', $locationId))
            ->select(
                'purchase_bill_items.product_id',
                'purchase_bill_items.product_variant_id',
                'purchase_bill_items.id',
                'purchase_bill_items.quantity',
                'purchase_bill_items.purchase_price',
                'purchase_bill_items.custom_size_value',
                'purchase_bill_items.pair_type',
                'purchase_bill_items.mrp',
                'purchase_bills.created_at'
            )
            ->get()
            ->groupBy('product_id');

        $allocationsGrouped = DB::table('purchase_allocations')
            ->join('purchase_items', 'purchase_items.id', '=', 'purchase_allocations.purchase_item_id')
            ->join('purchases', 'purchases.id', '=', 'purchase_items.purchase_id')
            ->whereIn('purchase_items.product_id', $productIds)
            ->whereNull('purchase_items.deleted_at')
            ->whereNull('purchases.deleted_at')
            ->where('purchases.status', 2)
            ->when($locationId, fn($q) => $q->where('purchase_allocations.location_id', $locationId))
            ->select('purchase_items.product_id', 'purchase_items.id', 'purchase_allocations.quantity', 'purchase_items.purchase_price', 'purchase_items.mrp', 'purchases.created_at')
            ->get()
            ->groupBy('product_id');

        $soldItemsGrouped = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereIn('order_items.product_id', $productIds)
            ->whereNull('order_items.deleted_at')
            ->whereNull('orders.deleted_at')
            ->where('orders.order_type', 'sale')
            ->whereIn('orders.status', [Order::STATUS_APPROVE, Order::STATUS_SHIPPED, Order::STATUS_OUT_FOR_DELIVERY, Order::STATUS_DELIVERED])
            ->when($locationId, fn($q) => $q->where('orders.location_id', $locationId))
            ->select('order_items.product_id', 'order_items.id', 'order_items.quantity', 'order_items.purchase_price')
            ->orderBy('orders.id', 'asc')
            ->get()
            ->groupBy('product_id');

        $transfersOutwardGrouped = DB::table('purchase_bill_items')
            ->join('purchase_bills', 'purchase_bills.id', '=', 'purchase_bill_items.purchase_bill_id')
            ->whereIn('purchase_bill_items.product_id', $productIds)
            ->whereNull('purchase_bill_items.deleted_at')
            ->whereNull('purchase_bills.deleted_at')
            ->where('purchase_bills.status', 2)
            ->when($locationId, fn($q) => $q->where('purchase_bills.from_location_id', $locationId))
            ->select(
                'purchase_bill_items.product_id',
                'purchase_bill_items.product_variant_id',
                'purchase_bill_items.id',
                'purchase_bill_items.quantity',
                'purchase_bill_items.purchase_price',
                'purchase_bill_items.custom_size_value',
                'purchase_bill_items.pair_type'
            )
            ->get()
            ->groupBy('product_id');

        $purchasesGrouped = DB::table('purchase_items')
            ->join('purchases', 'purchases.id', '=', 'purchase_items.purchase_id')
            ->whereIn('purchase_items.product_id', $productIds)
            ->whereNull('purchase_items.deleted_at')
            ->whereNull('purchases.deleted_at')
            ->where('purchases.status', 2)
            ->select('purchase_items.product_id', 'purchase_items.quantity', 'purchase_items.purchase_price')
            ->orderBy('purchase_items.id', 'desc')
            ->get()
            ->groupBy('product_id');

        $locationPairTotals = [];
        $locationLooseTotals = [];
        foreach ($locations as $location) {
            $locationPairTotals[$location->id] = 0;
            $locationLooseTotals[$location->id] = 0;
        }

        $totalPairUnits = 0;
        $totalLoosePcs = 0;
        $totalPurchaseValue = 0.0;
        $totalMrpValue = 0.0;
        $totalDirectPurchaseVal = 0.0;
        $totalTransferInVal = 0.0;
        $totalInwardVal = 0.0;
        $totalReturnVal = 0.0;
        $totalSalesCostVal = 0.0;

        foreach ($products as $product) {
            $invRows = $invByProduct->get($product->id, collect());

            $pTransfersIn = $transfersGrouped->get($product->id, collect());
            $pAllocationsIn = $allocationsGrouped->get($product->id, collect());
            $pDirectPurchases = $purchasesGrouped->get($product->id, collect());

            foreach ($pTransfersIn as $ti) {
                $unitP = $this->resolveItemPurchasePrice($product, $ti);
                $val = ((float)$ti->quantity * $unitP);
                $totalTransferInVal += $val;
                $totalInwardVal += $val;
            }

            if ($pAllocationsIn->isNotEmpty()) {
                foreach ($pAllocationsIn as $ai) {
                    $val = ((float)$ai->quantity * (float)$ai->purchase_price);
                    $totalDirectPurchaseVal += $val;
                    $totalInwardVal += $val;
                }
            } elseif (!$locationId) {
                foreach ($pDirectPurchases as $dp) {
                    $val = ((float)$dp->quantity * (float)$dp->purchase_price);
                    $totalDirectPurchaseVal += $val;
                    $totalInwardVal += $val;
                }
            }

            $pTransfersOut = $transfersOutwardGrouped->get($product->id, collect());
            foreach ($pTransfersOut as $to) {
                $unitP = $this->resolveItemPurchasePrice($product, $to);
                $totalReturnVal += ((float)$to->quantity * $unitP);
            }

            $pSold = $soldItemsGrouped->get($product->id, collect());
            foreach ($pSold as $si) {
                $totalSalesCostVal += (float)$si->purchase_price;
            }

            foreach ($locations as $location) {
                $qty = (int) $invRows->where('location_id', $location->id)->sum('quantity');

                if ($product->pair_product && $qty > 0) {
                    $sizes = collect($product->custom_sizes ?? [])->pluck('size')->map(fn($s) => (float) $s)->filter(fn($s) => $s > 0);
                    $pairSize = $sizes->count() > 0 ? (float) $sizes->max() : 1.0;
                    if ($pairSize <= 0)
                        $pairSize = 1.0;
                    $locationPairTotals[$location->id] += (int) floor($qty / $pairSize);
                    $locationLooseTotals[$location->id] += (int) ($qty % $pairSize);
                } else {
                    $locationLooseTotals[$location->id] += $qty;
                }
            }

            // 2. Strict target inventory rows for the selected location (or all locations if $locationId is null)
            $targetInvRows = $locationId ? $invRows->where('location_id', $locationId) : $invRows;
            $targetQty = (int) $targetInvRows->sum('quantity');

            if ($targetQty <= 0) {
                continue;
            }

            $sizes = collect($product->custom_sizes ?? [])->pluck('size')->map(fn($s) => (float) $s)->filter(fn($s) => $s > 0);
            $pairSize = ($product->pair_product && $sizes->count() > 0) ? (float) $sizes->max() : 1.0;
            if ($pairSize <= 0)
                $pairSize = 1.0;

            if ($product->pair_product) {
                $totalPairUnits += (int) floor($targetQty / $pairSize);
                $totalLoosePcs += (int) ($targetQty % $pairSize);
            } else {
                $totalLoosePcs += $targetQty;
            }
            // 3. FIFO batch netting stock valuation for physical stock on hand at this location
            $remainingQty = $product->pair_product ? ($targetQty / $pairSize) : (float) $targetQty;

            // Fetch transfer batches sent to this location AND direct purchase allocations to this location
            $transfers = $transfersGrouped->get($product->id, collect());
            $allocations = $allocationsGrouped->get($product->id, collect());

            $allBatchesList = $transfers->concat($allocations)->sortBy('created_at')->values();

            // Fetch sales and outward transfers from this location
            $soldItems = $soldItemsGrouped->get($product->id, collect());
            $transfersOutward = $transfersOutwardGrouped->get($product->id, collect());
            $allOutwardItems = $soldItems->concat($transfersOutward);

            $batches = [];
            foreach ($allBatchesList as $t) {
                $unitP = (isset($t->custom_size_value) || isset($t->pair_type))
                    ? $this->resolveItemPurchasePrice($product, $t)
                    : (float)$t->purchase_price;
                $batches[] = [
                    'id'    => $t->id,
                    'price' => $unitP,
                    'qty'   => (float)$t->quantity,
                ];
            }

            // Deduct outward stock from batches (matching purchase_price or FIFO)
            foreach ($allOutwardItems as $sale) {
                $sQty = (float)$sale->quantity;
                $sPrice = (float)$sale->purchase_price;

                $matchedIndex = null;
                if ($sPrice > 0 && $sQty > 0) {
                    $unitP = $sPrice / $sQty;
                    foreach ($batches as $idx => $bData) {
                        if ($bData['qty'] > 0 && abs($bData['price'] - $unitP) < 0.01) {
                            $matchedIndex = $idx;
                            break;
                        }
                    }
                }

                if ($matchedIndex !== null) {
                    $take = min($sQty, $batches[$matchedIndex]['qty']);
                    $batches[$matchedIndex]['qty'] -= $take;
                    $sQty -= $take;
                }

                if ($sQty > 0) {
                    foreach ($batches as &$bData) {
                        if ($bData['qty'] <= 0) continue;
                        $take = min($sQty, $bData['qty']);
                        $bData['qty'] -= $take;
                        $sQty -= $take;
                        if ($sQty <= 0) break;
                    }
                }
            }

            $productPurchVal = 0.0;
            $remainingNeed = $remainingQty;

            $reversedBatches = array_reverse($batches);
            foreach ($reversedBatches as $bData) {
                if ($remainingNeed <= 0) break;
                if ($bData['qty'] <= 0) continue;
                $take = min($remainingNeed, $bData['qty']);
                $productPurchVal += $take * $bData['price'];
                $remainingNeed -= $take;
            }

            if ($remainingNeed > 0) {
                $purchases = $purchasesGrouped->get($product->id, collect());

                foreach ($purchases as $p) {
                    if ($remainingNeed <= 0) break;
                    $take = min($remainingNeed, (float)$p->quantity);
                    $productPurchVal += $take * (float)$p->purchase_price;
                    $remainingNeed -= $take;
                }
            }

            if ($remainingNeed > 0 && (float)($product->purchase_price ?? 0) > 0) {
                $productPurchVal += $remainingNeed * (float) $product->purchase_price;
            }

            $unitMrpPrice = 0.0;
            if ($transfers->isNotEmpty() && (float)$transfers->last()->mrp > 0) {
                $unitMrpPrice = (float) $transfers->last()->mrp;
            } elseif ($product->pair_product && !empty($product->custom_sizes)) {
                $maxSizeRow = collect($product->custom_sizes)->sortBy(fn($s) => (float)($s['size'] ?? 0))->last();
                if ($maxSizeRow && isset($maxSizeRow['mrp']) && (float)$maxSizeRow['mrp'] > 0) {
                    $unitMrpPrice = (float) $maxSizeRow['mrp'];
                }
            }

            if ($unitMrpPrice <= 0) {
                if ((float)($product->mrp ?? 0) > 0) {
                    $unitMrpPrice = (float) $product->mrp;
                } else {
                    $unitMrpPrice = (float) $product->sale_price;
                }
            }

            $effectiveQty = $product->pair_product ? ($targetQty / $pairSize) : (float) $targetQty;
            $totalPurchaseValue += $productPurchVal;
            $totalMrpValue += $effectiveQty * $unitMrpPrice;
        }

        $batchPurchaseValue = $totalPurchaseValue;

        $targetLocation = $locationId ? $locations->firstWhere('id', $locationId) : null;
        $isDefaultLoc = $targetLocation ? (bool) $targetLocation->is_default : false;

        $totalDirectPurchaseVal = $exactDirectPurchaseTotal;
        $totalInwardVal = $totalDirectPurchaseVal + $totalTransferInVal;

        if ($locationId) {
            $totalPurchaseValue = max(0, $totalInwardVal - $totalReturnVal - $totalSalesCostVal);
        } else {
            $allBranchSum = 0.0;
            foreach ($locations as $loc) {
                $locRes = $this->computeStockTotals($productQuery, $locations, (int)$loc->id);
                $allBranchSum += (float) ($locRes['purchase_total'] ?? 0);
            }
            $totalPurchaseValue = $allBranchSum;
        }

        $locationTotals = [];
        foreach ($locations as $location) {
            $locationTotals[$location->id] = $this->formatStockReportQuantity($locationPairTotals[$location->id], $locationLooseTotals[$location->id]);
        }

        return [
            'location_totals'       => $locationTotals,
            'qty_total'             => $this->formatStockReportQuantity($totalPairUnits, $totalLoosePcs),
            'purchase_total'        => $totalPurchaseValue,
            'mrp_total'             => $totalMrpValue,
            'direct_purchase_total' => $totalDirectPurchaseVal,
            'transfer_in_total'     => $totalTransferInVal,
            'inward_total'          => $totalInwardVal,
            'return_total'          => $totalReturnVal,
            'sales_cost_total'      => $totalSalesCostVal,
            'location_pair_totals'  => $locationPairTotals,
            'location_loose_totals' => $locationLooseTotals,
            'total_pairs'           => $totalPairUnits,
            'total_loose'           => $totalLoosePcs,
        ];
    }

    public function purchases(Request $request)
    {
        $this->authorize('view purchase reports');

        $suppliers = Supplier::orderBy('name')->get(['id', 'name']);

        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');
        $supplierId = $request->query('supplier_id');
        $isGst = $request->query('is_gst');

        $user = auth()->user();
        $query = Purchase::query()
            ->where('purchases.status', Purchase::STATUS_APPROVE);

        if ($user->location_id && !$user->hasRole('super-admin')) {
            $allowedPurchaseIds = DB::table('purchase_allocations')
                ->join('purchase_items', 'purchase_items.id', '=', 'purchase_allocations.purchase_item_id')
                ->where('purchase_allocations.location_id', $user->location_id)
                ->pluck('purchase_items.purchase_id')
                ->unique();
            $query->whereIn('purchases.id', $allowedPurchaseIds);
        }

        if ($startDate) {
            $query->whereDate('purchases.created_at', '>=', $startDate);
        }
        if ($endDate) {
            $query->whereDate('purchases.created_at', '<=', $endDate);
        }
        if ($supplierId) {
            $query->where('purchases.supplier_id', $supplierId);
        }
        if ($isGst !== null && $isGst !== '') {
            $query->where('purchases.is_gst', (bool) $isGst);
        }

        // Totals via 1 combined fast SQL aggregate query
        $stats = (clone $query)
            ->selectRaw('
                COALESCE(SUM(purchases.total_amount), 0) as total_purchases,
                COUNT(purchases.id) as invoice_count,
                COALESCE(SUM(GREATEST(0, purchases.total_amount - purchases.paid_amount)), 0) as total_pending
            ')
            ->first();

        $totalPurchases = (float) ($stats->total_purchases ?? 0);
        $invoiceCount = (int) ($stats->invoice_count ?? 0);
        $confirmedCount = $invoiceCount;
        $totalPendingAmount = (float) ($stats->total_pending ?? 0);

        // Purchase by Supplier (Donut Chart) via fast direct SQL grouping
        $supplierMap = $suppliers->pluck('name', 'id');
        $rawSupplierTotals = (clone $query)
            ->selectRaw('purchases.supplier_id, SUM(purchases.total_amount) as total')
            ->groupBy('purchases.supplier_id')
            ->orderByDesc('total')
            ->pluck('total', 'purchases.supplier_id')
            ->toArray();

        $supplierData = [];
        foreach ($rawSupplierTotals as $supId => $tot) {
            $name = $supplierMap[$supId] ?? 'Unknown';
            $supplierData[$name] = (float) $tot;
        }

        // Purchases Over Time (Monthly Chart) via SQL
        $purchasesTrend = (clone $query)
            ->selectRaw("DATE_FORMAT(purchases.created_at, '%Y-%m') as month, SUM(purchases.total_amount) as total")
            ->groupBy(DB::raw("DATE_FORMAT(purchases.created_at, '%Y-%m')"))
            ->orderBy('month', 'asc')
            ->pluck('total', 'month')
            ->map(fn($v) => (float) $v)
            ->toArray();

        // Return empty collections for initial Blade shell; DataTables AJAX loads paginated rows
        $invoices = collect();
        $productPurchases = collect();

        return view('reports.purchases', compact(
            'invoices',
            'suppliers',
            'totalPurchases',
            'invoiceCount',
            'confirmedCount',
            'totalPendingAmount',
            'supplierData',
            'purchasesTrend',
            'productPurchases',
            'startDate',
            'endDate',
            'supplierId',
            'isGst'
        ));
    }

    public function purchasesData(Request $request)
    {
        $this->authorize('view purchase reports');

        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');
        $supplierId = $request->query('supplier_id');
        $isGst = $request->query('is_gst');
        $searchValue = $request->input('search.value');

        $user = auth()->user();
        $query = Purchase::query()
            ->where('purchases.status', Purchase::STATUS_APPROVE);

        if ($user->location_id && !$user->hasRole('super-admin')) {
            $allowedPurchaseIds = DB::table('purchase_allocations')
                ->join('purchase_items', 'purchase_items.id', '=', 'purchase_allocations.purchase_item_id')
                ->where('purchase_allocations.location_id', $user->location_id)
                ->pluck('purchase_items.purchase_id')
                ->unique();
            $query->whereIn('purchases.id', $allowedPurchaseIds);
        }

        if ($startDate) {
            $query->whereDate('purchases.created_at', '>=', $startDate);
        }
        if ($endDate) {
            $query->whereDate('purchases.created_at', '<=', $endDate);
        }
        if ($supplierId) {
            $query->where('purchases.supplier_id', $supplierId);
        }
        if ($isGst !== null && $isGst !== '') {
            $query->where('purchases.is_gst', (bool) $isGst);
        }

        if ($searchValue) {
            $query->where(function ($sub) use ($searchValue) {
                $sub
                    ->where('purchases.invoice_no', 'like', "%{$searchValue}%")
                    ->orWhereHas('supplier', function ($sq) use ($searchValue) {
                        $sq->where('name', 'like', "%{$searchValue}%");
                    });
            });
        }

        $recordsTotal = Purchase::where('status', Purchase::STATUS_APPROVE)->count();
        $recordsFiltered = (clone $query)->count();

        $start = (int) $request->input('start', 0);
        $length = (int) $request->input('length', 25);
        if ($length <= 0)
            $length = 25;

        $orderColumnMap = [
            1 => 'invoice_no',
            2 => 'supplier',
            3 => 'status',
            4 => 'total_amount',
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

        if ($sortKey === 'supplier') {
            $query->leftJoin('suppliers as supp', 'purchases.supplier_id', '=', 'supp.id')
                  ->select('purchases.*')
                  ->orderBy('supp.name', $sortDir);
        } elseif ($sortKey === 'invoice_no') {
            $query->orderByRaw("LENGTH(purchases.invoice_no) {$sortDir}")
                  ->orderBy("purchases.invoice_no", $sortDir);
        } else {
            $query->orderBy("purchases.{$sortKey}", $sortDir);
        }
        $query->orderBy('purchases.id', 'desc');

        $invoices = (clone $query)
            ->with(['supplier:id,name'])
            ->skip($start)
            ->take($length)
            ->get();

        $data = [];
        foreach ($invoices as $invoice) {
            $statusBadge = '<span class="badge bg-label-success">Approve</span>';
            $actions = '
                <div class="dropdown table-action-dropdown">
                    <button class="btn btn-sm btn-label-primary action-dropdown-btn dropdown-toggle" data-bs-toggle="dropdown" data-bs-boundary="viewport" aria-expanded="false">
                        <span>Actions</span>
                    </button>
                    <div class="dropdown-menu dropdown-menu-end action-dropdown-menu m-0">
                        <a href="' . route('admin.purchases.show', $invoice->id) . '" class="dropdown-item">
                            <i class="ti ti-eye me-2"></i>View
                        </a>
                    </div>
                </div>';

            $data[] = [
                'id'               => $invoice->id,
                'invoice_no'       => '<code>' . e($invoice->invoice_no) . '</code>',
                'raw_invoice_no'   => $invoice->invoice_no,
                'supplier'         => '<span class="fw-semibold">' . e($invoice->supplier->name ?? 'Unknown') . '</span>',
                'raw_supplier'     => $invoice->supplier->name ?? '',
                'status'           => $statusBadge,
                'total_amount'     => format_price($invoice->total_amount),
                'raw_total_amount' => (float) $invoice->total_amount,
                'actions'          => $actions,
                'date_group'       => $invoice->created_at->format('d M Y'),
                'date_sort'        => $invoice->created_at->format('Ymd'),
            ];
        }

        return response()->json([
            'draw' => (int) $request->input('draw', 1),
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'data' => $data,
        ]);
    }

    public function purchasesProductsData(Request $request)
    {
        $this->authorize('view purchase reports');

        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');
        $supplierId = $request->query('supplier_id');
        $isGst = $request->query('is_gst');
        $searchValue = $request->input('search.value');

        $user = auth()->user();
        $productPurchasesQuery = PurchaseItem::query()
            ->join('purchases', 'purchases.id', '=', 'purchase_items.purchase_id')
            ->where('purchases.status', Purchase::STATUS_APPROVE);

        if ($startDate) {
            $productPurchasesQuery->whereDate('purchases.created_at', '>=', $startDate);
        }
        if ($endDate) {
            $productPurchasesQuery->whereDate('purchases.created_at', '<=', $endDate);
        }
        if ($supplierId) {
            $productPurchasesQuery->where('purchases.supplier_id', $supplierId);
        }
        if ($isGst !== null && $isGst !== '') {
            $productPurchasesQuery->where('purchases.is_gst', (bool) $isGst);
        }
        if ($user->location_id && !$user->hasRole('super-admin')) {
            $allowedPurchaseIds = DB::table('purchase_allocations')
                ->join('purchase_items', 'purchase_items.id', '=', 'purchase_allocations.purchase_item_id')
                ->where('purchase_allocations.location_id', $user->location_id)
                ->pluck('purchase_items.purchase_id')
                ->unique();
            $productPurchasesQuery->whereIn('purchases.id', $allowedPurchaseIds);
        }

        if ($searchValue) {
            $productPurchasesQuery->whereHas('product', function ($pq) use ($searchValue) {
                $pq
                    ->where('name', 'like', "%{$searchValue}%")
                    ->orWhere('barcode', 'like', "%{$searchValue}%");
            });
        }

        $groupedQuery = (clone $productPurchasesQuery)
            ->selectRaw('purchase_items.product_id, SUM(purchase_items.quantity) as qty_purchased, SUM(purchase_items.total) as total_cost')
            ->groupBy('purchase_items.product_id');

        $recordsTotal = DB::table('purchase_items')->distinct('product_id')->count('product_id');
        $recordsFiltered = DB::table(DB::raw("({$groupedQuery->toSql()}) as sub"))
            ->mergeBindings($groupedQuery->getQuery())
            ->count();

        $start = (int) $request->input('start', 0);
        $length = (int) $request->input('length', 25);
        if ($length <= 0)
            $length = 25;

        $orderColumnMap = [
            1 => 'product',
            2 => 'barcode',
            3 => 'qty_purchased',
            4 => 'total_cost',
        ];

        $orderArr = $request->input('order', []);
        $sortKey = 'qty_purchased';
        $sortDir = 'desc';
        if (!empty($orderArr) && isset($orderArr[0]['column'], $orderArr[0]['dir'])) {
            $colIdx = (int) $orderArr[0]['column'];
            $dir = strtolower($orderArr[0]['dir']) === 'asc' ? 'asc' : 'desc';
            if (isset($orderColumnMap[$colIdx])) {
                $sortKey = $orderColumnMap[$colIdx];
                $sortDir = $dir;
            }
        }

        if ($sortKey === 'product') {
            $groupedQuery->leftJoin('products as p', 'purchase_items.product_id', '=', 'p.id')
                         ->orderBy('p.name', $sortDir);
        } elseif ($sortKey === 'barcode') {
            $groupedQuery->leftJoin('products as p', 'purchase_items.product_id', '=', 'p.id')
                         ->orderBy('p.barcode', $sortDir);
        } else {
            $groupedQuery->orderBy($sortKey, $sortDir);
        }

        $productPurchases = $groupedQuery
            ->skip($start)
            ->take($length)
            ->with(['product:id,name,barcode', 'product.primaryImage'])
            ->get();

        $data = [];
        foreach ($productPurchases as $item) {
            $prodName = e($item->product->name ?? 'Unknown');
            $prodUrl = route('admin.products.show', $item->product_id);
            $imgUrl = $item->product?->primary_image_url ?? asset('website/assets/images/no-image.svg');

            $prodHtml = '
                <div class="d-flex align-items-center">
                    <img src="' . $imgUrl . '" alt="' . $prodName . '" class="rounded me-3 product-thumbnail" style="width: 40px; height: 40px; object-fit: cover;">
                    <a href="' . $prodUrl . '" class="fw-semibold">' . $prodName . '</a>
                </div>';

            $data[] = [
                'product'          => $prodHtml,
                'raw_product_name' => $item->product->name ?? '',
                'barcode'          => '<code>' . e($item->product->barcode ?? '-') . '</code>',
                'raw_barcode'      => $item->product->barcode ?? '',
                'qty_purchased'    => '<span class="fw-bold text-info">' . (int) $item->qty_purchased . '</span>',
                'raw_qty_purchased'=> (int) $item->qty_purchased,
                'total_cost'       => '<span class="fw-bold text-success">' . format_price($item->total_cost) . '</span>',
                'raw_total_cost'   => (float) $item->total_cost,
            ];
        }

        return response()->json([
            'draw' => (int) $request->input('draw', 1),
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'data' => $data,
        ]);
    }

    public function sales(Request $request)
    {
        $this->authorize('view sale reports');

        $user = auth()->user();
        $isRestricted = $user->location_id && !$user->hasRole('super-admin');
        if ($isRestricted) {
            $locations = Location::where('id', $user->location_id)->get(['id', 'name']);
            $locationId = $user->location_id;
        } else {
            $locations = Location::where('status', 1)->orderBy('name')->get(['id', 'name']);
            $locationId = $request->query('location_id');
        }
        $customers = Customer::when($isRestricted, fn($q) => $q->where('location_id', $user->location_id))
            ->orderBy('name')
            ->get(['id', 'name']);

        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');
        $paymentStatus = $request->query('payment_status');
        $paymentMethod = $request->query('payment_method');
        $isGst = $request->query('is_gst');

        $query = Order::query()
            ->where('orders.order_type', 'sale')
            ->whereIn('orders.status', [Order::STATUS_APPROVE, Order::STATUS_SHIPPED, Order::STATUS_OUT_FOR_DELIVERY, Order::STATUS_DELIVERED])
            ->when($user->location_id && !$user->hasRole('super-admin'), fn($q) => $q->where('orders.location_id', $user->location_id));

        if ($startDate) {
            $query->whereDate('orders.created_at', '>=', $startDate);
        }
        if ($endDate) {
            $query->whereDate('orders.created_at', '<=', $endDate);
        }
        if ($locationId) {
            $query->where('orders.location_id', $locationId);
        }
        if ($paymentStatus) {
            $query->where('orders.payment_status', $paymentStatus);
        }
        if ($paymentMethod) {
            $query->where('orders.payment_method', $paymentMethod);
        }
        if ($isGst !== null && $isGst !== '') {
            $query->where('orders.is_gst', (bool) $isGst);
        }

        // Summary metrics via fast SQL aggregates
        $totalSales = (float) (clone $query)->sum('orders.final_amount');
        $totalGstAmount = (float) (clone $query)->sum('orders.tax_amount');
        $totalTaxableAmount = (float) (clone $query)->selectRaw('SUM(COALESCE(orders.final_amount, 0) - COALESCE(orders.tax_amount, 0)) as taxable')->value('taxable');
        $orderCount = (int) (clone $query)->count();
        $avgOrderValue = $orderCount > 0 ? $totalSales / $orderCount : 0.0;
        $paidCount = (int) (clone $query)->where('orders.payment_status', Order::PAYMENT_STATUS_PAID)->count();
        $partialCount = (int) (clone $query)->where('orders.payment_status', Order::PAYMENT_STATUS_PARTIAL)->count();
        $pendingCount = (int) (clone $query)->where('orders.payment_status', Order::PAYMENT_STATUS_PENDING)->count();

        // Calculate pending amount across all non-declined orders matching filter
        $pendingQuery = Order::query()
            ->where('orders.order_type', 'sale')
            ->where('orders.status', '!=', Order::STATUS_CANCELLED)
            ->when($user->location_id && !$user->hasRole('super-admin'), fn($q) => $q->where('orders.location_id', $user->location_id));

        if ($startDate) {
            $pendingQuery->whereDate('orders.created_at', '>=', $startDate);
        }
        if ($endDate) {
            $pendingQuery->whereDate('orders.created_at', '<=', $endDate);
        }
        if ($locationId) {
            $pendingQuery->where('orders.location_id', $locationId);
        }
        if ($paymentStatus) {
            $pendingQuery->where('orders.payment_status', $paymentStatus);
        }
        if ($paymentMethod) {
            $pendingQuery->where('orders.payment_method', $paymentMethod);
        }
        if ($isGst !== null && $isGst !== '') {
            $pendingQuery->where('orders.is_gst', (bool) $isGst);
        }

        $totalPendingAmount = (float) (clone $pendingQuery)
            ->where('orders.payment_status', '!=', Order::PAYMENT_STATUS_PAID)
            ->selectRaw('SUM(GREATEST(0, orders.final_amount - (COALESCE(orders.paid_cash_amount, 0) + COALESCE(orders.paid_online_amount, 0)))) as pending')
            ->value('pending');

        // Sales Over Time (Monthly Chart Data) via SQL
        $salesTrend = (clone $query)
            ->selectRaw("DATE_FORMAT(orders.created_at, '%Y-%m') as month, SUM(orders.final_amount) as total")
            ->groupBy(DB::raw("DATE_FORMAT(orders.created_at, '%Y-%m')"))
            ->orderBy('month', 'asc')
            ->pluck('total', 'month')
            ->map(fn($v) => (float) $v)
            ->toArray();

        // Sales by Payment Method via SQL
        $paidOrdersTotals = (clone $query)
            ->whereIn('orders.payment_status', [Order::PAYMENT_STATUS_PAID, Order::PAYMENT_STATUS_PARTIAL])
            ->selectRaw('
                SUM(CASE 
                    WHEN COALESCE(paid_cash_amount, 0) <= 0 AND COALESCE(paid_online_amount, 0) <= 0 AND payment_status = ? AND LOWER(COALESCE(payment_method, "")) NOT IN ("online", "razorpay") THEN final_amount 
                    ELSE COALESCE(paid_cash_amount, 0) 
                END) as cash_total,
                SUM(CASE 
                    WHEN COALESCE(paid_cash_amount, 0) <= 0 AND COALESCE(paid_online_amount, 0) <= 0 AND payment_status = ? AND LOWER(COALESCE(payment_method, "")) IN ("online", "razorpay") THEN final_amount 
                    ELSE COALESCE(paid_online_amount, 0) 
                END) as online_total
            ', [Order::PAYMENT_STATUS_PAID, Order::PAYMENT_STATUS_PAID])
            ->first();

        $cashTotal = (float) ($paidOrdersTotals->cash_total ?? 0);
        $onlineTotal = (float) ($paidOrdersTotals->online_total ?? 0);

        $paymentMethodData = [];
        if ($cashTotal > 0) {
            $paymentMethodData['Cash'] = $cashTotal;
        }
        if ($onlineTotal > 0) {
            $paymentMethodData['Online'] = $onlineTotal;
        }

        // Return empty collections for initial Blade shell; DataTables AJAX loads paginated rows
        $orders = collect();
        $productSales = collect();

        return view('reports.sales', compact(
            'orders',
            'locations',
            'customers',
            'totalSales',
            'totalTaxableAmount',
            'totalGstAmount',
            'orderCount',
            'avgOrderValue',
            'paidCount',
            'partialCount',
            'pendingCount',
            'totalPendingAmount',
            'salesTrend',
            'paymentMethodData',
            'productSales',
            'startDate',
            'endDate',
            'locationId',
            'paymentStatus',
            'paymentMethod',
            'isGst'
        ));
    }

    public function salesData(Request $request)
    {
        $this->authorize('view sale reports');

        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');
        $locationId = $request->query('location_id');
        $paymentStatus = $request->query('payment_status');
        $paymentMethod = $request->query('payment_method');
        $isGst = $request->query('is_gst');
        $searchValue = $request->input('search.value');

        $user = auth()->user();
        $query = Order::query()
            ->where('orders.order_type', 'sale')
            ->whereIn('orders.status', [Order::STATUS_APPROVE, Order::STATUS_SHIPPED, Order::STATUS_OUT_FOR_DELIVERY, Order::STATUS_DELIVERED])
            ->when($user->location_id && !$user->hasRole('super-admin'), fn($q) => $q->where('orders.location_id', $user->location_id));

        if ($startDate) {
            $query->whereDate('orders.created_at', '>=', $startDate);
        }
        if ($endDate) {
            $query->whereDate('orders.created_at', '<=', $endDate);
        }
        if ($locationId) {
            $query->where('orders.location_id', $locationId);
        }
        if ($paymentStatus) {
            $query->where('orders.payment_status', $paymentStatus);
        }
        if ($paymentMethod) {
            $query->where('orders.payment_method', $paymentMethod);
        }
        if ($isGst !== null && $isGst !== '') {
            $query->where('orders.is_gst', (bool) $isGst);
        }

        if ($searchValue) {
            $query->where(function ($sub) use ($searchValue) {
                $sub
                    ->where('orders.order_no', 'like', "%{$searchValue}%")
                    ->orWhereHas('customer', function ($cq) use ($searchValue) {
                        $cq->where('name', 'like', "%{$searchValue}%");
                    });
            });
        }

        $recordsTotal = Order::where('order_type', 'sale')->whereIn('status', [Order::STATUS_APPROVE, Order::STATUS_SHIPPED, Order::STATUS_OUT_FOR_DELIVERY, Order::STATUS_DELIVERED])->count();
        $recordsFiltered = (clone $query)->count();

        $start = (int) $request->input('start', 0);
        $length = (int) $request->input('length', 25);
        if ($length <= 0)
            $length = 25;

        $orderColumnMap = [
            1 => 'order_no',
            2 => 'customer',
            3 => 'location',
            4 => 'payment_status',
            5 => 'payment_method',
            6 => 'final_amount',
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
                  ->orderByRaw("COALESCE(cust.name, 'Walk-in Customer') {$sortDir}");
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
        $query->orderBy('orders.id', 'desc');

        $orders = (clone $query)
            ->with(['customer:id,name', 'location:id,name', 'user:id,name'])
            ->skip($start)
            ->take($length)
            ->get();

        $data = [];
        foreach ($orders as $order) {
            $pmText = match (strtolower((string) ($order->payment_method ?? ''))) {
                'online_cash' => 'Online + Cash',
                'cod'         => 'COD',
                'upi'         => 'UPI',
                ''            => '-',
                default       => ucwords(str_replace('_', ' + ', (string) $order->payment_method)),
            };
            $pmBadge = '<span class="badge bg-label-info">' . e($pmText) . '</span>';
            $psBadge = '<span class="badge bg-label-success">Paid</span>';
            if ((int) $order->payment_status === Order::PAYMENT_STATUS_PARTIAL) {
                $psBadge = '<span class="badge bg-label-warning">Partially Paid</span>';
            } elseif ((int) $order->payment_status === Order::PAYMENT_STATUS_PENDING) {
                $psBadge = '<span class="badge bg-label-danger">Pending</span>';
            }

            $actions = '
                <div class="dropdown table-action-dropdown">
                    <button class="btn btn-sm btn-label-primary action-dropdown-btn dropdown-toggle" data-bs-toggle="dropdown" data-bs-boundary="viewport" aria-expanded="false">
                        <span>Actions</span>
                    </button>
                    <div class="dropdown-menu dropdown-menu-end action-dropdown-menu m-0">
                        <a href="' . route('admin.sales.show', $order->id) . '" class="dropdown-item">
                            <i class="ti ti-eye me-2"></i>View
                        </a>
                    </div>
                </div>';

            $data[] = [
                'id'               => $order->id,
                'invoice_no'       => '<code>' . e($order->order_no) . '</code>',
                'raw_invoice_no'   => $order->order_no,
                'customer'         => '<span class="fw-semibold">' . e($order->customer->name ?? 'Walk-in Customer') . '</span>',
                'raw_customer'     => $order->customer->name ?? 'Walk-in Customer',
                'location'         => e($order->location->name ?? '-'),
                'raw_location'     => $order->location->name ?? '',
                'payment_method'   => $pmBadge,
                'raw_payment_method'=> $pmText,
                'payment_status'   => $psBadge,
                'raw_payment_status'=> (int) $order->payment_status,
                'final_amount'     => format_price($order->final_amount),
                'raw_final_amount' => (float) $order->final_amount,
                'actions'          => $actions,
                'date_group'       => $order->created_at->format('d M Y'),
                'date_sort'        => $order->created_at->format('Ymd'),
            ];
        }

        return response()->json([
            'draw' => (int) $request->input('draw', 1),
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'data' => $data,
        ]);
    }

    public function salesProductsData(Request $request)
    {
        $this->authorize('view sale reports');

        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');
        $locationId = $request->query('location_id');
        $paymentStatus = $request->query('payment_status');
        $paymentMethod = $request->query('payment_method');
        $isGst = $request->query('is_gst');
        $searchValue = $request->input('search.value');

        $user = auth()->user();
        $productSalesQuery = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.order_type', 'sale')
            ->whereIn('orders.status', [Order::STATUS_APPROVE, Order::STATUS_SHIPPED, Order::STATUS_OUT_FOR_DELIVERY, Order::STATUS_DELIVERED]);

        if ($startDate) {
            $productSalesQuery->whereDate('orders.created_at', '>=', $startDate);
        }
        if ($endDate) {
            $productSalesQuery->whereDate('orders.created_at', '<=', $endDate);
        }
        if ($locationId) {
            $productSalesQuery->where('orders.location_id', $locationId);
        }
        if ($paymentStatus) {
            $productSalesQuery->where('orders.payment_status', $paymentStatus);
        }
        if ($paymentMethod) {
            $productSalesQuery->where('orders.payment_method', $paymentMethod);
        }
        if ($isGst !== null && $isGst !== '') {
            $productSalesQuery->where('orders.is_gst', (bool) $isGst);
        }

        if ($searchValue) {
            $productSalesQuery->whereHas('product', function ($pq) use ($searchValue) {
                $pq
                    ->where('name', 'like', "%{$searchValue}%")
                    ->orWhere('barcode', 'like', "%{$searchValue}%");
            });
        }

        $groupedQuery = (clone $productSalesQuery)
            ->selectRaw('
                order_items.product_id, 
                SUM(order_items.quantity) as qty_sold, 
                SUM(
                    CASE 
                        WHEN orders.final_amount > 0 THEN 
                            order_items.total * (
                                orders.final_amount / 
                                NULLIF((SELECT SUM(oi.total) FROM order_items oi WHERE oi.order_id = orders.id), 0)
                            )
                        ELSE order_items.total
                    END
                ) as total_revenue
            ')
            ->groupBy('order_items.product_id');

        $recordsTotal = DB::table('order_items')->distinct('product_id')->count('product_id');
        $recordsFiltered = DB::table(DB::raw("({$groupedQuery->toSql()}) as sub"))
            ->mergeBindings($groupedQuery->getQuery())
            ->count();

        $start = (int) $request->input('start', 0);
        $length = (int) $request->input('length', 25);
        if ($length <= 0)
            $length = 25;

        $orderColumnMap = [
            1 => 'product',
            2 => 'barcode',
            3 => 'qty_sold',
            4 => 'total_revenue',
        ];

        $orderArr = $request->input('order', []);
        $sortKey = 'qty_sold';
        $sortDir = 'desc';
        if (!empty($orderArr) && isset($orderArr[0]['column'], $orderArr[0]['dir'])) {
            $colIdx = (int) $orderArr[0]['column'];
            $dir = strtolower($orderArr[0]['dir']) === 'asc' ? 'asc' : 'desc';
            if (isset($orderColumnMap[$colIdx])) {
                $sortKey = $orderColumnMap[$colIdx];
                $sortDir = $dir;
            }
        }

        if ($sortKey === 'product') {
            $groupedQuery->leftJoin('products as p', 'order_items.product_id', '=', 'p.id')
                         ->orderBy('p.name', $sortDir);
        } elseif ($sortKey === 'barcode') {
            $groupedQuery->leftJoin('products as p', 'order_items.product_id', '=', 'p.id')
                         ->orderBy('p.barcode', $sortDir);
        } else {
            $groupedQuery->orderBy($sortKey, $sortDir);
        }

        $productSales = $groupedQuery
            ->skip($start)
            ->take($length)
            ->with(['product:id,name,barcode', 'product.primaryImage'])
            ->get();

        $data = [];
        foreach ($productSales as $item) {
            $prodName = e($item->product->name ?? 'Unknown');
            $prodUrl = route('admin.products.show', $item->product_id);
            $imgUrl = $item->product?->primary_image_url ?? asset('website/assets/images/no-image.svg');

            $prodHtml = '
                <div class="d-flex align-items-center">
                    <img src="' . $imgUrl . '" alt="' . $prodName . '" class="rounded me-3 product-thumbnail" style="width: 40px; height: 40px; object-fit: cover;">
                    <a href="' . $prodUrl . '" class="fw-semibold">' . $prodName . '</a>
                </div>';

            $data[] = [
                'product'          => $prodHtml,
                'raw_product_name' => $item->product->name ?? '',
                'barcode'          => '<code>' . e($item->product->barcode ?? '-') . '</code>',
                'raw_barcode'      => $item->product->barcode ?? '',
                'qty_sold'         => '<span class="fw-bold text-info">' . (int) $item->qty_sold . '</span>',
                'raw_qty_sold'     => (int) $item->qty_sold,
                'total_revenue'    => '<span class="fw-bold text-success">' . format_price($item->total_revenue) . '</span>',
                'raw_total_revenue'=> (float) $item->total_revenue,
            ];
        }

        return response()->json([
            'draw' => (int) $request->input('draw', 1),
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'data' => $data,
        ]);
    }

    public function profitLoss(Request $request)
    {
        $this->authorize('view profit loss reports');

        $user = auth()->user();
        if ($user->location_id && !$user->hasRole('super-admin')) {
            $locations = Location::where('id', $user->location_id)->get(['id', 'name']);
            $locationId = $user->location_id;
        } else {
            $locations = Location::where('status', 1)->orderBy('name')->get(['id', 'name']);
            $locationId = $request->query('location_id');
        }

        $startDate = $request->query('start_date');
        $endDate   = $request->query('end_date');

        $salesQuery = Order::query()
            ->whereNull('orders.deleted_at')
            ->where('orders.order_type', 'sale')
            ->whereIn('orders.status', [Order::STATUS_APPROVE, Order::STATUS_SHIPPED, Order::STATUS_OUT_FOR_DELIVERY, Order::STATUS_DELIVERED])
            ->when($user->location_id && !$user->hasRole('super-admin'), fn($q) => $q->where('orders.location_id', $user->location_id));

        if ($startDate) {
            $salesQuery->whereDate('orders.created_at', '>=', $startDate);
        }
        if ($endDate) {
            $salesQuery->whereDate('orders.created_at', '<=', $endDate);
        }
        if ($locationId) {
            $salesQuery->where('orders.location_id', $locationId);
        }

        $totalRevenue = (float) (clone $salesQuery)
            ->selectRaw('SUM(COALESCE(orders.final_amount, 0)) as total_rev')
            ->value('total_rev');

        $productProfitabilityQuery = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->leftJoin('products', 'products.id', '=', 'order_items.product_id')
            ->leftJoin('product_variants', 'product_variants.id', '=', 'order_items.product_variant_id')
            ->whereNull('orders.deleted_at')
            ->where('orders.order_type', 'sale')
            ->whereIn('orders.status', [Order::STATUS_APPROVE, Order::STATUS_SHIPPED, Order::STATUS_OUT_FOR_DELIVERY, Order::STATUS_DELIVERED])
            ->when($user->location_id && !$user->hasRole('super-admin'), fn($q) => $q->where('orders.location_id', $user->location_id));

        if ($startDate) {
            $productProfitabilityQuery->whereDate('orders.created_at', '>=', $startDate);
        }
        if ($endDate) {
            $productProfitabilityQuery->whereDate('orders.created_at', '<=', $endDate);
        }
        if ($locationId) {
            $productProfitabilityQuery->where('orders.location_id', $locationId);
        }

        $baseCogsQuery = clone $productProfitabilityQuery;

        $productProfitabilityRaw = $productProfitabilityQuery
            ->selectRaw('
                order_items.product_id,
                products.name,
                products.barcode,
                products.pair_product,
                SUM(
                    order_items.quantity * CASE 
                        WHEN order_items.custom_size_value IS NOT NULL AND order_items.custom_size_value > 0 THEN order_items.custom_size_value
                        WHEN products.pair_product = 1 AND (order_items.pair_type = "pair" OR order_items.pair_type IS NULL) THEN 2.0
                        ELSE 1.0
                    END
                ) as qty_sold,
                SUM(order_items.total) as total_revenue,
                SUM(
                    COALESCE(order_items.purchase_price, order_items.quantity * COALESCE(product_variants.purchase_price, products.purchase_price, 0))
                ) as total_cost
            ')
            ->groupBy('order_items.product_id', 'products.name', 'products.barcode', 'products.pair_product')
            ->orderByDesc('order_items.product_id')
            ->get();

        $totalCogs = (float) $productProfitabilityRaw->sum('total_cost');

        $productProfitability = [];

        $expensesQuery = Expense::query()
            ->when($user->location_id && !$user->hasRole('super-admin'), fn($q) => $q->where('expenses.location_id', $user->location_id));
        if ($startDate) {
            $expensesQuery->whereDate('expenses.expense_date', '>=', $startDate);
        }
        if ($endDate) {
            $expensesQuery->whereDate('expenses.expense_date', '<=', $endDate);
        }
        if ($locationId) {
            $expensesQuery->where('expenses.location_id', $locationId);
        }

        $totalExpenses = (float) (clone $expensesQuery)->sum('expenses.amount');

        $totalTax = (float) (clone $salesQuery)
            ->selectRaw('SUM(COALESCE(orders.tax_amount, 0)) as total_tax')
            ->value('total_tax');

        $netProfit = $totalRevenue - $totalCogs - $totalExpenses - $totalTax;
        $profitMargin = $totalRevenue > 0 ? ($netProfit / $totalRevenue) * 100 : 0.0;

        $monthlyRevenueMap = (clone $salesQuery)
            ->selectRaw("DATE_FORMAT(orders.created_at, '%Y-%m') as month, SUM(COALESCE(orders.final_amount, 0)) as total_rev")
            ->groupBy(DB::raw("DATE_FORMAT(orders.created_at, '%Y-%m')"))
            ->pluck('total_rev', 'month')
            ->toArray();

        $monthlyExpensesMap = (clone $expensesQuery)
            ->selectRaw("DATE_FORMAT(expenses.expense_date, '%Y-%m') as month, SUM(expenses.amount) as total_exp")
            ->groupBy(DB::raw("DATE_FORMAT(expenses.expense_date, '%Y-%m')"))
            ->pluck('total_exp', 'month')
            ->toArray();

        $monthlyCogsMap = (clone $baseCogsQuery)
            ->selectRaw("DATE_FORMAT(orders.created_at, '%Y-%m') as month, SUM(COALESCE(order_items.purchase_price, order_items.quantity * COALESCE(product_variants.purchase_price, products.purchase_price, 0))) as cogs")
            ->groupBy(DB::raw("DATE_FORMAT(orders.created_at, '%Y-%m')"))
            ->pluck('cogs', 'month')
            ->toArray();

        $monthlyTaxMap = (clone $salesQuery)
            ->selectRaw("DATE_FORMAT(orders.created_at, '%Y-%m') as month, SUM(COALESCE(orders.tax_amount, 0)) as total_tax")
            ->groupBy(DB::raw("DATE_FORMAT(orders.created_at, '%Y-%m')"))
            ->pluck('total_tax', 'month')
            ->toArray();

        $allMonths = collect(array_merge(
            array_keys($monthlyRevenueMap),
            array_keys($monthlyExpensesMap),
            array_keys($monthlyCogsMap),
            array_keys($monthlyTaxMap)
        ))->unique()->sort()->values();

        $monthlyRevenue  = [];
        $monthlyCogs     = [];
        $monthlyExpenses = [];
        $monthlyTax      = [];

        foreach ($allMonths as $month) {
            $monthlyRevenue[$month]  = (float) ($monthlyRevenueMap[$month] ?? 0.0);
            $monthlyCogs[$month]     = (float) ($monthlyCogsMap[$month] ?? 0.0);
            $monthlyExpenses[$month] = (float) ($monthlyExpensesMap[$month] ?? 0.0);
            $monthlyTax[$month]      = (float) ($monthlyTaxMap[$month] ?? 0.0);
        }

        return view('reports.profit-loss', compact(
            'locations',
            'totalRevenue',
            'totalCogs',
            'totalExpenses',
            'totalTax',
            'netProfit',
            'profitMargin',
            'productProfitability',
            'monthlyRevenue',
            'monthlyCogs',
            'monthlyExpenses',
            'monthlyTax',
            'startDate',
            'endDate',
            'locationId'
        ));
    }

    public function profitLossData(Request $request)
    {
        $this->authorize('view profit loss reports');

        $user = auth()->user();
        $startDate  = $request->query('start_date');
        $endDate    = $request->query('end_date');
        $locationId = ($user->location_id && !$user->hasRole('super-admin')) ? $user->location_id : $request->query('location_id');
        $searchValue = $request->input('search.value');

        $productProfitabilityQuery = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->leftJoin('products', 'products.id', '=', 'order_items.product_id')
            ->leftJoin('product_variants', 'product_variants.id', '=', 'order_items.product_variant_id')
            ->whereNull('orders.deleted_at')
            ->where('orders.order_type', 'sale')
            ->whereIn('orders.status', [Order::STATUS_APPROVE, Order::STATUS_SHIPPED, Order::STATUS_OUT_FOR_DELIVERY, Order::STATUS_DELIVERED])
            ->when($user->location_id && !$user->hasRole('super-admin'), fn($q) => $q->where('orders.location_id', $user->location_id));

        if ($startDate) {
            $productProfitabilityQuery->whereDate('orders.created_at', '>=', $startDate);
        }
        if ($endDate) {
            $productProfitabilityQuery->whereDate('orders.created_at', '<=', $endDate);
        }
        if ($locationId) {
            $productProfitabilityQuery->where('orders.location_id', $locationId);
        }

        if ($searchValue) {
            $productProfitabilityQuery->where(function($pq) use ($searchValue) {
                $pq->where('products.name', 'like', "%{$searchValue}%")
                   ->orWhere('products.barcode', 'like', "%{$searchValue}%");
            });
        }

        $groupedQuery = (clone $productProfitabilityQuery)
            ->selectRaw('
                order_items.product_id,
                products.name,
                products.barcode,
                products.pair_product,
                SUM(
                    order_items.quantity * CASE 
                        WHEN order_items.custom_size_value IS NOT NULL AND order_items.custom_size_value > 0 THEN order_items.custom_size_value
                        WHEN products.pair_product = 1 AND (order_items.pair_type = "pair" OR order_items.pair_type IS NULL) THEN 2.0
                        ELSE 1.0
                    END
                ) as qty_sold,
                SUM(order_items.total) as total_revenue,
                SUM(
                    COALESCE(order_items.purchase_price, order_items.quantity * COALESCE(product_variants.purchase_price, products.purchase_price, 0))
                ) as total_cost
            ')
            ->groupBy('order_items.product_id', 'products.name', 'products.barcode', 'products.pair_product');

        $recordsTotal = DB::table('order_items')->distinct('product_id')->count('product_id');
        $recordsFiltered = DB::table(DB::raw("({$groupedQuery->toSql()}) as sub"))
            ->mergeBindings($groupedQuery->getQuery())
            ->count();

        $start = (int) $request->input('start', 0);
        $length = (int) $request->input('length', 25);
        if ($length <= 0) $length = 25;

        $orderColumnMap = [
            1 => 'product',
            2 => 'barcode',
            3 => 'qty_sold',
            4 => 'total_revenue',
            5 => 'total_cost',
            6 => 'profit',
            7 => 'margin',
        ];

        $orderArr = $request->input('order', []);
        $sortKey = 'total_revenue';
        $sortDir = 'desc';
        if (!empty($orderArr) && isset($orderArr[0]['column'], $orderArr[0]['dir'])) {
            $colIdx = (int) $orderArr[0]['column'];
            $dir = strtolower($orderArr[0]['dir']) === 'asc' ? 'asc' : 'desc';
            if (isset($orderColumnMap[$colIdx])) {
                $sortKey = $orderColumnMap[$colIdx];
                $sortDir = $dir;
            }
        }

        $qtyExpr = 'SUM(order_items.quantity * CASE WHEN order_items.custom_size_value IS NOT NULL AND order_items.custom_size_value > 0 THEN order_items.custom_size_value WHEN products.pair_product = 1 AND (order_items.pair_type = "pair" OR order_items.pair_type IS NULL) THEN 2.0 ELSE 1.0 END)';
        $revenueExpr = 'SUM(order_items.total)';
        $costExpr = 'SUM(COALESCE(order_items.purchase_price, order_items.quantity * COALESCE(product_variants.purchase_price, products.purchase_price, 0)))';

        if ($sortKey === 'product') {
            $groupedQuery->orderBy('products.name', $sortDir);
        } elseif ($sortKey === 'barcode') {
            $groupedQuery->orderBy('products.barcode', $sortDir);
        } elseif ($sortKey === 'qty_sold') {
            $groupedQuery->orderByRaw("COALESCE(products.pair_product, 0) ASC, {$qtyExpr} {$sortDir}");
        } elseif ($sortKey === 'total_revenue') {
            $groupedQuery->orderByRaw("{$revenueExpr} {$sortDir}");
        } elseif ($sortKey === 'total_cost') {
            $groupedQuery->orderByRaw("{$costExpr} {$sortDir}");
        } elseif ($sortKey === 'profit') {
            $groupedQuery->orderByRaw("({$revenueExpr} - {$costExpr}) {$sortDir}");
        } elseif ($sortKey === 'margin') {
            $groupedQuery->orderByRaw("
                CASE 
                    WHEN {$revenueExpr} > 0 THEN 
                        (({$revenueExpr} - {$costExpr}) / {$revenueExpr}) * 100 
                    ELSE 0 
                END {$sortDir}
            ");
        } else {
            $groupedQuery->orderByRaw("{$revenueExpr} {$sortDir}");
        }

        $rows = $groupedQuery
            ->skip($start)
            ->take($length)
            ->get();

        $productIds = $rows->pluck('product_id')->filter()->unique();
        $productsMap = Product::whereIn('id', $productIds)->get()->keyBy('id');
        $productImagesMap = ProductImage::whereIn('product_id', $productIds)
            ->where('is_primary', true)
            ->pluck('image_path', 'product_id');

        $data = [];
        foreach ($rows as $row) {
            $prodName = e($row->name ?? 'Unknown');
            $prodUrl = route('admin.products.show', $row->product_id);
            $imgPath = $productImagesMap[$row->product_id] ?? null;
            $imgUrl = $imgPath ? asset('uploads/'.$imgPath) : asset('website/assets/images/placeholder.png');
            $productObj = $productsMap->get($row->product_id);
            $prodRevenue = (float)$row->total_revenue;
            $prodCost = (float)$row->total_cost;
            $prodProfit = $prodRevenue - $prodCost;
            $prodMargin = $prodRevenue > 0 ? ($prodProfit / $prodRevenue) * 100 : 0.0;

            $prodHtml = '
                <div class="d-flex align-items-center">
                    <img src="' . $imgUrl . '" alt="' . $prodName . '" class="rounded me-3 product-thumbnail" style="width: 40px; height: 40px; object-fit: cover;">
                    <a href="' . $prodUrl . '" class="fw-semibold">' . $prodName . '</a>
                </div>';

            $profitBadge = '<span class="' . ($prodProfit >= 0 ? 'text-success' : 'text-danger') . ' fw-semibold">' . format_price($prodProfit) . '</span>';
            $marginBadge = '<span class="badge ' . ($prodProfit >= 0 ? 'bg-label-success' : 'bg-label-danger') . '">' . round($prodMargin, 1) . '%</span>';

            $breakdownHtml = '';
            $orderItems = OrderItem::where('product_id', $row->product_id)
                ->whereHas('order', function ($q) use ($user, $startDate, $endDate, $locationId) {
                    $q->whereNull('orders.deleted_at')
                      ->where('orders.order_type', 'sale')
                      ->whereIn('orders.status', [Order::STATUS_APPROVE, Order::STATUS_SHIPPED, Order::STATUS_OUT_FOR_DELIVERY, Order::STATUS_DELIVERED]);
                    if ($startDate) $q->whereDate('orders.created_at', '>=', $startDate);
                    if ($endDate) $q->whereDate('orders.created_at', '<=', $endDate);
                    if ($locationId) $q->where('orders.location_id', $locationId);
                })->get();

            $pairItems = $orderItems->filter(function($item) use ($productObj) {
                return ($item->custom_size_value && (float)$item->custom_size_value > 0) ||
                       ($item->pair_type === 'pair') ||
                       ($productObj && $productObj->pair_product);
            });

            if ($pairItems->isNotEmpty()) {
                $fallbackSize = (float) (collect($productObj?->custom_sizes ?? [])->pluck('size')->max() ?: 2);
                $bdText = $pairItems->groupBy(function($item) use ($fallbackSize) {
                    if ($item->custom_size_value && (float)$item->custom_size_value > 0) {
                        return (float)$item->custom_size_value;
                    }
                    return $fallbackSize;
                })
                ->sortKeys()
                ->map(function ($sizeGroup, $size) {
                    $sizeLabel = rtrim(rtrim(number_format((float) $size, 2), '0'), '.');
                    $packCount = $sizeGroup->sum('quantity');
                    return $packCount . ' Pair' . ($packCount > 1 ? 's' : '') . ' × ' . $sizeLabel . 'pcs';
                })
                ->implode(', ');

                if ($bdText !== '') {
                    $breakdownHtml = '<br><small class="text-muted" style="font-size:0.75rem;">(' . e($bdText) . ')</small>';
                }
            }

            $formattedQty = format_stock_quantity($productObj, (float) $row->qty_sold);

            $data[] = [
                'product'          => $prodHtml,
                'raw_product'      => $row->name ?? '',
                'barcode'          => '<code>' . e($row->barcode ?? '-') . '</code>',
                'raw_barcode'      => $row->barcode ?? '',
                'qty_sold'         => '<span class="fw-semibold">' . $formattedQty . '</span>' . $breakdownHtml,
                'raw_qty_sold'     => (float) $row->qty_sold,
                'total_revenue'    => '<span class="text-success fw-semibold">' . format_price($prodRevenue) . '</span>',
                'raw_total_revenue'=> (float) $prodRevenue,
                'total_cost'       => '<span class="text-danger fw-semibold">' . format_price($prodCost) . '</span>',
                'raw_total_cost'   => (float) $prodCost,
                'profit'           => $profitBadge,
                'raw_profit'       => (float) $prodProfit,
                'margin'           => $marginBadge,
                'raw_margin'       => (float) $prodMargin,
            ];
        }

        return response()->json([
            'draw'            => (int) $request->input('draw', 1),
            'recordsTotal'    => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'data'            => $data,
        ]);
    }

    public function exportProfitLossExcel(Request $request)
    {
        $this->authorize('view profit loss reports');

        $user = auth()->user();
        if ($user->location_id && !$user->hasRole('super-admin')) {
            $locationId = $user->location_id;
        } else {
            $locationId = $request->query('location_id');
        }

        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');

        $salesQuery = Order::query()
            ->whereNull('orders.deleted_at')
            ->where('orders.order_type', 'sale')
            ->whereIn('orders.status', [Order::STATUS_APPROVE, Order::STATUS_SHIPPED, Order::STATUS_OUT_FOR_DELIVERY, Order::STATUS_DELIVERED])
            ->whereIn('orders.payment_status', [Order::PAYMENT_STATUS_PAID, Order::PAYMENT_STATUS_PARTIAL])
            ->when($user->location_id && !$user->hasRole('super-admin'), fn($q) => $q->where('orders.location_id', $user->location_id));

        if ($startDate) {
            $salesQuery->whereDate('orders.created_at', '>=', $startDate);
        }
        if ($endDate) {
            $salesQuery->whereDate('orders.created_at', '<=', $endDate);
        }
        if ($locationId) {
            $salesQuery->where('orders.location_id', $locationId);
        }

        $totalRevenue = (float) (clone $salesQuery)
            ->selectRaw('SUM(COALESCE(orders.paid_cash_amount, 0) + COALESCE(orders.paid_online_amount, 0)) as total_rev')
            ->value('total_rev');

        $productProfitabilityQuery = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->leftJoin('products', 'products.id', '=', 'order_items.product_id')
            ->leftJoin('product_variants', 'product_variants.id', '=', 'order_items.product_variant_id')
            ->whereNull('orders.deleted_at')
            ->where('orders.order_type', 'sale')
            ->whereIn('orders.status', [Order::STATUS_APPROVE, Order::STATUS_SHIPPED, Order::STATUS_OUT_FOR_DELIVERY, Order::STATUS_DELIVERED])
            ->whereIn('orders.payment_status', [Order::PAYMENT_STATUS_PAID, Order::PAYMENT_STATUS_PARTIAL])
            ->when($user->location_id && !$user->hasRole('super-admin'), fn($q) => $q->where('orders.location_id', $user->location_id));

        if ($startDate) {
            $productProfitabilityQuery->whereDate('orders.created_at', '>=', $startDate);
        }
        if ($endDate) {
            $productProfitabilityQuery->whereDate('orders.created_at', '<=', $endDate);
        }
        if ($locationId) {
            $productProfitabilityQuery->where('orders.location_id', $locationId);
        }

        $productProfitability = $productProfitabilityQuery
            ->selectRaw('
                order_items.product_id,
                products.name,
                products.barcode,
                products.pair_product,
                SUM(
                    order_items.quantity * CASE 
                        WHEN order_items.custom_size_value IS NOT NULL AND order_items.custom_size_value > 0 THEN order_items.custom_size_value
                        WHEN products.pair_product = 1 AND (order_items.pair_type = "pair" OR order_items.pair_type IS NULL) THEN 2.0
                        ELSE 1.0
                    END
                ) as qty_sold,
                SUM(order_items.total) as total_revenue,
                SUM(order_items.quantity * COALESCE(product_variants.purchase_price, products.purchase_price, 0)) as total_cost
            ')
            ->groupBy('order_items.product_id', 'products.name', 'products.barcode', 'products.pair_product')
            ->orderByRaw('COALESCE(products.pair_product, 0) ASC, SUM(order_items.total) DESC')
            ->get();

        $totalCogs = (float) $productProfitability->sum('total_cost');

        $expensesQuery = Expense::query()
            ->when($user->location_id && !$user->hasRole('super-admin'), fn($q) => $q->where('expenses.location_id', $user->location_id));
        if ($startDate) {
            $expensesQuery->whereDate('expenses.expense_date', '>=', $startDate);
        }
        if ($endDate) {
            $expensesQuery->whereDate('expenses.expense_date', '<=', $endDate);
        }
        if ($locationId) {
            $expensesQuery->where('expenses.location_id', $locationId);
        }
        $totalExpenses = (float) $expensesQuery->sum('expenses.amount');
        
        $totalTax = (float) (clone $salesQuery)
            ->selectRaw('SUM(COALESCE(orders.tax_amount, 0)) as total_tax')
            ->value('total_tax');

        $netProfit = $totalRevenue - $totalCogs - $totalExpenses - $totalTax;
        $profitMargin = $totalRevenue > 0 ? ($netProfit / $totalRevenue) * 100 : 0.0;

        if ($totalRevenue <= 0 && $totalExpenses <= 0 && $totalTax <= 0 && $productProfitability->isEmpty()) {
            return redirect()->back()->with('error', 'No data found for the selected filters. Nothing to export.');
        }

        $locationName = $locationId ? (Location::find($locationId)->name ?? 'All Locations') : 'All Locations';

        $spreadsheet = new Spreadsheet();

        $titleStyle = [
            'font' => ['bold' => true, 'size' => 13, 'color' => ['rgb' => '111827']],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical'   => Alignment::VERTICAL_CENTER,
            ],
            'fill' => [
                'fillType'   => Fill::FILL_SOLID,
                'startColor' => ['rgb' => 'F2F4F7'],
            ],
        ];

        $headerStyle = [
            'font' => ['bold' => true, 'color' => ['rgb' => '1D2939'], 'size' => 11],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EAECF0']],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ];

        $borderStyle = [
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => 'D0D5DD'],
                ],
            ],
        ];

        // Sheet 1: P&L Overview & Product Profitability
        $sheet1 = $spreadsheet->getActiveSheet();
        $sheet1->setTitle('P&L Overview');

        $sheet1->mergeCells('A1:B1');
        $sheet1->setCellValue('A1', 'P&L Overview Data (' . $locationName . ')');
        $sheet1->getStyle('A1:B1')->applyFromArray($titleStyle);
        $sheet1->getRowDimension(1)->setRowHeight(30);

        $headers1 = ['Metric', 'Amount'];
        $sheet1->setCellValue('A2', $headers1[0]);
        $sheet1->setCellValue('B2', $headers1[1]);

        $sheet1->getStyle('A2:B2')->applyFromArray($headerStyle);
        $sheet1->getRowDimension(2)->setRowHeight(26);

        $overviewData = [
            ['Total Revenue', '₹' . number_format($totalRevenue, 2)],
            ['Cost of Goods Sold (COGS)', '₹' . number_format($totalCogs, 2)],
            ['Operating Expenses', '₹' . number_format($totalExpenses, 2)],
            ['GST / Tax Amount', '₹' . number_format($totalTax, 2)],
            ['Net Profit / (Loss)', '₹' . number_format($netProfit, 2)],
            ['Profit Margin (%)', number_format($profitMargin, 2) . '%'],
        ];

        $r = 3;
        foreach ($overviewData as $row) {
            $sheet1->setCellValue('A' . $r, $row[0]);
            $sheet1->setCellValue('B' . $r, $row[1]);
            $sheet1->getRowDimension($r)->setRowHeight(20);
            $r++;
        }

        $sheet1->getStyle('A2:B' . ($r - 1))->applyFromArray($borderStyle);
        $sheet1->getStyle('B3:B' . ($r - 1))->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $sheet1->getStyle('A6:B7')->getFont()->setBold(true);

        $r1_breakdown = 10;
        $sheet1->mergeCells('A' . $r1_breakdown . ':H' . $r1_breakdown);
        $sheet1->setCellValue('A' . $r1_breakdown, 'Product Profitability Breakdown Data (' . $locationName . ')');
        $sheet1->getStyle('A' . $r1_breakdown . ':H' . $r1_breakdown)->applyFromArray($titleStyle);
        $sheet1->getRowDimension($r1_breakdown)->setRowHeight(30);

        $headers2 = ['#', 'Product Name', 'Barcode', 'Qty Sold', 'Total Revenue', 'Purchase Cost', 'Net Profit', 'Margin (%)'];
        $columns2 = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H'];

        $r1_header = $r1_breakdown + 1;
        foreach ($headers2 as $colIdx => $headerText) {
            $sheet1->setCellValue($columns2[$colIdx] . $r1_header, $headerText);
        }
        $sheet1->getStyle('A' . $r1_header . ':H' . $r1_header)->applyFromArray($headerStyle);
        $sheet1->getRowDimension($r1_header)->setRowHeight(26);

        $rowIndex1 = $r1_header + 1;
        $sumQtySold = 0;
        $sumRevenue = 0;
        $sumCost = 0;
        $sumNetProfit = 0;

        if ($productProfitability->isNotEmpty()) {
            $productIds = $productProfitability->pluck('product_id')->filter()->unique();
            $productsMap = Product::whereIn('id', $productIds)->get()->keyBy('id');

            $idx = 1;
            foreach ($productProfitability as $item) {
                $productObj = $productsMap->get($item->product_id);
                $qty = (int) $item->qty_sold;
                $formattedQty = format_stock_quantity($productObj, (float) $qty);
                $rev = (float) $item->total_revenue;
                $cost = (float) $item->total_cost;
                $net = $rev - $cost;
                $margin = $rev > 0 ? round(($net / $rev) * 100, 1) : 0;

                $sumQtySold += $qty;
                $sumRevenue += $rev;
                $sumCost += $cost;
                $sumNetProfit += $net;

                $sheet1->setCellValue('A' . $rowIndex1, $idx++);
                $sheet1->setCellValue('B' . $rowIndex1, $item->name ?? 'Unknown');
                $sheet1->setCellValue('C' . $rowIndex1, $item->barcode ?? '-');
                $sheet1->setCellValue('D' . $rowIndex1, $formattedQty);
                $sheet1->setCellValue('E' . $rowIndex1, '₹' . number_format($rev, 2));
                $sheet1->setCellValue('F' . $rowIndex1, '₹' . number_format($cost, 2));
                $sheet1->setCellValue('G' . $rowIndex1, '₹' . number_format($net, 2));
                $sheet1->setCellValue('H' . $rowIndex1, $margin . '%');

                $sheet1->getRowDimension($rowIndex1)->setRowHeight(20);
                $rowIndex1++;
            }

            $overallMargin1 = $sumRevenue > 0 ? round(($sumNetProfit / $sumRevenue) * 100, 1) : 0;
            $sheet1->setCellValue('A' . $rowIndex1, 'Total');
            $sheet1->setCellValue('D' . $rowIndex1, $sumQtySold . ' Pcs');
            $sheet1->setCellValue('E' . $rowIndex1, '₹' . number_format($sumRevenue, 2));
            $sheet1->setCellValue('F' . $rowIndex1, '₹' . number_format($sumCost, 2));
            $sheet1->setCellValue('G' . $rowIndex1, '₹' . number_format($sumNetProfit, 2));
            $sheet1->setCellValue('H' . $rowIndex1, $overallMargin1 . '%');

            $sheet1->getStyle('A' . $rowIndex1 . ':H' . $rowIndex1)->getFont()->setBold(true);
            $sheet1->getStyle('A' . $rowIndex1 . ':H' . $rowIndex1)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('EAECF0');
            $sheet1->getRowDimension($rowIndex1)->setRowHeight(22);
            $rowIndex1++;
        }

        $sheet1->getStyle('A' . ($r1_header + 1) . ':H' . ($rowIndex1 - 1))->applyFromArray($borderStyle);
        $sheet1->getStyle('A' . $r1_header . ':A' . ($rowIndex1 - 1))->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet1->getStyle('C' . $r1_header . ':C' . ($rowIndex1 - 1))->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet1->getStyle('D' . ($r1_header + 1) . ':H' . ($rowIndex1 - 1))->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

        foreach ($columns2 as $colLetter) {
            $sheet1->getColumnDimension($colLetter)->setAutoSize(true);
        }

        // Sheet 2: Product Profitability Breakdown
        $sheet2 = $spreadsheet->createSheet();
        $sheet2->setTitle('Product Profitability');

        $sheet2->mergeCells('A1:H1');
        $sheet2->setCellValue('A1', 'Product Profitability Breakdown Data (' . $locationName . ')');
        $sheet2->getStyle('A1:H1')->applyFromArray($titleStyle);
        $sheet2->getRowDimension(1)->setRowHeight(30);

        foreach ($headers2 as $colIdx => $headerText) {
            $sheet2->setCellValue($columns2[$colIdx] . '2', $headerText);
        }

        $sheet2->getStyle('A2:H2')->applyFromArray($headerStyle);
        $sheet2->getRowDimension(2)->setRowHeight(26);

        if ($productProfitability->isNotEmpty()) {
            $rowIndex2 = 3;
            $idx2 = 1;
            foreach ($productProfitability as $item) {
                $productObj = $productsMap->get($item->product_id);
                $qty = (int) $item->qty_sold;
                $formattedQty = format_stock_quantity($productObj, (float) $qty);
                $rev = (float) $item->total_revenue;
                $cost = (float) $item->total_cost;
                $net = $rev - $cost;
                $margin = $rev > 0 ? round(($net / $rev) * 100, 1) : 0;

                $sheet2->setCellValue('A' . $rowIndex2, $idx2++);
                $sheet2->setCellValue('B' . $rowIndex2, $item->name ?? 'Unknown');
                $sheet2->setCellValue('C' . $rowIndex2, $item->barcode ?? '-');
                $sheet2->setCellValue('D' . $rowIndex2, $formattedQty);
                $sheet2->setCellValue('E' . $rowIndex2, '₹' . number_format($rev, 2));
                $sheet2->setCellValue('F' . $rowIndex2, '₹' . number_format($cost, 2));
                $sheet2->setCellValue('G' . $rowIndex2, '₹' . number_format($net, 2));
                $sheet2->setCellValue('H' . $rowIndex2, $margin . '%');

                $sheet2->getRowDimension($rowIndex2)->setRowHeight(20);
                $rowIndex2++;
            }

            $overallMargin2 = $sumRevenue > 0 ? round(($sumNetProfit / $sumRevenue) * 100, 1) : 0;
            $sheet2->setCellValue('A' . $rowIndex2, 'Total');
            $sheet2->setCellValue('D' . $rowIndex2, $sumQtySold);
            $sheet2->setCellValue('E' . $rowIndex2, '₹' . number_format($sumRevenue, 2));
            $sheet2->setCellValue('F' . $rowIndex2, '₹' . number_format($sumCost, 2));
            $sheet2->setCellValue('G' . $rowIndex2, '₹' . number_format($sumNetProfit, 2));
            $sheet2->setCellValue('H' . $rowIndex2, $overallMargin2 . '%');

            $sheet2->getStyle('A' . $rowIndex2 . ':H' . $rowIndex2)->getFont()->setBold(true);
            $sheet2->getStyle('A' . $rowIndex2 . ':H' . $rowIndex2)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('EAECF0');
            $sheet2->getRowDimension($rowIndex2)->setRowHeight(22);

            $sheet2->getStyle('A2:H' . $rowIndex2)->applyFromArray($borderStyle);
            $sheet2->getStyle('A2:A' . $rowIndex2)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet2->getStyle('C2:C' . $rowIndex2)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet2->getStyle('D2:G' . $rowIndex2)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            $sheet2->getStyle('H2:H' . $rowIndex2)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        } else {
            $sheet2->setCellValue('A3', 'No product profitability data found.');
            $sheet2->mergeCells('A3:H3');
            $sheet2->getStyle('A2:H3')->applyFromArray($borderStyle);
        }

        foreach ($columns2 as $colLetter) {
            $sheet2->getColumnDimension($colLetter)->setAutoSize(true);
        }

        $spreadsheet->setActiveSheetIndex(0);

        ActivityLogger::log('Reports', 'export', null, null, null, 'Profit & Loss report exported to Excel');

        $writer = new Xlsx($spreadsheet);
        $filename = 'profit_loss_report_' . date('Ymd_His') . '.xlsx';

        return response()->streamDownload(function () use ($writer) {
            $writer->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'max-age=0',
        ]);
    }

    public function exportProductsExcel(Request $request)
    {
        $this->authorize('view product reports');

        $subCategoryId = $request->query('sub_category_id') ?: $request->query('category_id');
        $status = $request->query('status');
        $stockStatus = $request->query('stock');

        $user = auth()->user();
        if ($user->location_id && !$user->hasRole('super-admin')) {
            $locations = Location::where('id', $user->location_id)->get();
        } else {
            $locations = Location::where('status', 1)->orderBy('name')->get();
        }

        $query = Product::with(['category', 'subCategory', 'primaryImage', 'inventories', 'variants.attributeValue.attribute']);

        if ($subCategoryId) {
            $query->where('sub_category_id', $subCategoryId);
        }
        if ($status) {
            $query->where('status', $status);
        }

        $products = $query->orderBy('name')->get();
        Product::preloadVariantStock($products);

        $productsList = collect();
        foreach ($products as $product) {
            $sizes = collect($product->custom_sizes ?? [])->pluck('size')->map(fn($s) => (float) $s)->filter(fn($s) => $s > 0);
            $pairSize = ($product->pair_product && $sizes->count() > 0) ? (float) $sizes->max() : 1.0;
            if ($pairSize <= 0)
                $pairSize = 1.0;

            if ($product->type === 'variable') {
                $variantStock = $product->getVariantStock();
                $parentLocStock = [];
                foreach ($locations as $location) {
                    $locVariantSum = array_sum($variantStock[$location->id]['variants'] ?? []);
                    $locParent = (int) ($variantStock[$location->id]['parent'] ?? 0);
                    if ($locVariantSum > 0) {
                        $parentLocStock[$location->id] = $locVariantSum;
                    } else {
                        $parentLocStock[$location->id] = max(0, $locParent);
                    }
                }
                $parentStock = array_sum($parentLocStock);

                if ($parentStock <= 0) {
                    foreach ($locations as $location) {
                        $inventory = $product->inventories->firstWhere('location_id', $location->id);
                        $parentLocStock[$location->id] = $inventory ? (int) $inventory->quantity : 0;
                    }
                    $parentStock = array_sum($parentLocStock);
                }

                $productsList->push([
                    'product'        => $product,
                    'pair_size'      => $pairSize,
                    'name'           => $product->name,
                    'barcode'        => $product->barcode,
                    'sub_category'   => $product->subCategory->name ?? '-',
                    'purchase_price' => (float) $product->purchase_price,
                    'sale_price'     => (float) $product->sale_price,
                    'total_stock'    => $parentStock,
                    'status'         => $product->status,
                    'variant_name'   => null,
                ]);

                foreach ($product->variants as $v) {
                    $vStock = 0;
                    if ($user->location_id && !$user->hasRole('super-admin')) {
                        $vStock = max(0, (int) ($variantStock[$user->location_id]['variants'][$v->id] ?? 0));
                    } else {
                        foreach ($locations as $location) {
                            $vStock += max(0, (int) ($variantStock[$location->id]['variants'][$v->id] ?? 0));
                        }
                    }
                    $attrName = $v->attributeValue->attribute->name ?? '';
                    $valName = $v->attributeValue->value ?? '';

                    $productsList->push([
                        'product'        => $product,
                        'pair_size'      => $pairSize,
                        'name'           => $product->name,
                        'barcode'        => $v->barcode ?: $product->barcode,
                        'sub_category'   => $product->subCategory->name ?? '-',
                        'purchase_price' => (float) $v->purchase_price,
                        'sale_price'     => (float) $v->sale_price,
                        'total_stock'    => $vStock,
                        'status'         => $v->status,
                        'variant_name'   => "{$attrName}: {$valName}",
                    ]);
                }
            } else {
                $totalStock = (int) $product->inventories
                    ->when($user->location_id && !$user->hasRole('super-admin'), fn($col) => $col->where('location_id', $user->location_id))
                    ->sum('quantity');

                $productsList->push([
                    'product'        => $product,
                    'pair_size'      => $pairSize,
                    'name'           => $product->name,
                    'barcode'        => $product->barcode,
                    'sub_category'   => $product->subCategory->name ?? '-',
                    'purchase_price' => (float) $product->purchase_price,
                    'sale_price'     => (float) $product->sale_price,
                    'total_stock'    => $totalStock,
                    'status'         => $product->status,
                    'variant_name'   => null,
                ]);
            }
        }

        if ($status) {
            $productsList = $productsList->where('status', $status);
        }
        if ($stockStatus === 'in') {
            $productsList = $productsList->where('total_stock', '>', 0);
        } elseif ($stockStatus === 'out') {
            $productsList = $productsList->where('total_stock', '<=', 0);
        }

        if ($productsList->isEmpty()) {
            return redirect()->back()->with('error', 'No data found for the selected filters. Nothing to export.');
        }

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Products Report');

        $titleStyle = [
            'font' => ['bold' => true, 'size' => 13, 'color' => ['rgb' => '111827']],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical'   => Alignment::VERTICAL_CENTER,
            ],
            'fill' => [
                'fillType'   => Fill::FILL_SOLID,
                'startColor' => ['rgb' => 'F2F4F7'],
            ],
        ];

        $sheet->mergeCells('A1:I1');
        $sheet->setCellValue('A1', 'Products Report Data');
        $sheet->getStyle('A1:I1')->applyFromArray($titleStyle);
        $sheet->getRowDimension(1)->setRowHeight(30);

        // Headers
        $headers = ['#', 'Product Name', 'Barcode', 'Sub Category', 'Purchase Price', 'Sale Price', 'Margin', 'Stock', 'Status'];
        $columns = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I'];

        foreach ($headers as $colIdx => $headerText) {
            $colLetter = $columns[$colIdx];
            $sheet->setCellValue($colLetter . '2', $headerText);
        }

        // Style Header Row
        $headerStyle = [
            'font' => [
                'bold' => true,
                'color' => ['rgb' => '1D2939'],
                'size' => 11,
            ],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => 'EAECF0'],
            ],
            'alignment' => [
                'vertical' => Alignment::VERTICAL_CENTER,
            ],
        ];
        $sheet->getStyle('A2:I2')->applyFromArray($headerStyle);
        $sheet->getRowDimension(2)->setRowHeight(26);

        // Populate Data Rows
        $rowIndex = 3;
        $totalPairs = 0;
        $totalLoosePcs = 0;

        foreach ($productsList as $idx => $item) {
            $statusText = ($item['status'] == 1 || $item['status'] === 'active') ? 'Active' : 'Inactive';
            $name = $item['name'] . ($item['variant_name'] ? ' (' . $item['variant_name'] . ')' : '');

            $purchasePrice = $item['purchase_price'];
            $salePrice = $item['sale_price'];
            $marginAmt = $salePrice - $purchasePrice;
            $marginPct = $purchasePrice > 0 ? round(($marginAmt / $purchasePrice) * 100, 1) : 0;
            $marginStr = '₹' . number_format($marginAmt, 2) . ' (' . $marginPct . '%)';

            /** @var Product $prod */
            $prod = $item['product'];
            $stockQty = (int) $item['total_stock'];

            if ($stockQty > 0) {
                if ($prod->pair_product) {
                    $pSize = $item['pair_size'] > 0 ? $item['pair_size'] : 1;
                    $totalPairs += (int) floor($stockQty / $pSize);
                    $totalLoosePcs += (int) ($stockQty % $pSize);
                } else {
                    $totalLoosePcs += $stockQty;
                }
            }

            $stockDisplay = $prod->formatStockDisplay($stockQty, ', ');

            $sheet->setCellValue('A' . $rowIndex, $idx + 1);
            $sheet->setCellValue('B' . $rowIndex, $name);
            $sheet->setCellValue('C' . $rowIndex, $item['barcode'] ?? '');
            $sheet->setCellValue('D' . $rowIndex, $item['sub_category'] ?? '-');
            $sheet->setCellValue('E' . $rowIndex, '₹' . number_format($purchasePrice, 2));
            $sheet->setCellValue('F' . $rowIndex, '₹' . number_format($salePrice, 2));
            $sheet->setCellValue('G' . $rowIndex, $marginStr);
            $sheet->setCellValue('H' . $rowIndex, $stockDisplay);
            $sheet->setCellValue('I' . $rowIndex, $statusText);

            $sheet->getRowDimension($rowIndex)->setRowHeight(20);
            $rowIndex++;
        }

        $lastRow = $rowIndex - 1;

        // Thin Border for all cells in table
        $borderStyle = [
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => 'D0D5DD'],
                ],
            ],
        ];
        $sheet->getStyle('A2:I' . $lastRow)->applyFromArray($borderStyle);

        // Alignments
        $sheet->getStyle('A2:A' . $lastRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('E3:H' . $lastRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $sheet->getStyle('I2:I' . $lastRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        // Auto-adjust Column Widths
        foreach ($columns as $colLetter) {
            $sheet->getColumnDimension($colLetter)->setAutoSize(true);
        }

        ActivityLogger::log('Reports', 'export', null, null, null, 'Products report exported to Excel');

        $writer = new Xlsx($spreadsheet);
        $filename = 'products_report_' . date('Ymd_His') . '.xlsx';

        return response()->streamDownload(function () use ($writer) {
            $writer->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'max-age=0',
        ]);
    }

    public function exportStockInventoryExcel(Request $request)
    {
        $this->authorize('view stock inventory reports');

        $user = auth()->user();
        $isRestricted = $user->location_id && !$user->hasRole('super-admin');
        $locationId = $isRestricted ? $user->location_id : ($request->input('location_id') ? (int) $request->input('location_id') : null);

        if ($locationId) {
            $locations = Location::where('id', $locationId)->get();
        } else {
            $locations = Location::where('status', 1)->orderBy('name')->get();
        }

        $stockStatus = $request->input('stock');

        $variantMatches = null;
        $query = $this->stockInventoryFilteredQuery($request, $locationId, $variantMatches);
        $products = $variantMatches === null
            ? $query->with(['category', 'subCategory', 'primaryImage', 'inventories.location', 'variants.attributeValue.attribute'])->get()
            : collect();
        $productIds = $products->pluck('id');

        $transferPriceMap = DB::table('purchase_bill_items')
            ->join('purchase_bills', 'purchase_bills.id', '=', 'purchase_bill_items.purchase_bill_id')
            ->whereIn('purchase_bill_items.product_id', $productIds)
            ->whereNull('purchase_bill_items.deleted_at')
            ->whereNull('purchase_bills.deleted_at')
            ->where('purchase_bills.status', 2)
            ->when($locationId, fn($q) => $q->where('purchase_bills.to_location_id', $locationId))
            ->select('purchase_bill_items.product_id', 'purchase_bill_items.purchase_price', 'purchase_bill_items.mrp')
            ->orderBy('purchase_bill_items.id', 'asc')
            ->get()
            ->groupBy('product_id');

        $purchasePriceMap = DB::table('purchase_items')
            ->join('purchases', 'purchases.id', '=', 'purchase_items.purchase_id')
            ->leftJoin('products', 'products.id', '=', 'purchase_items.product_id')
            ->whereIn('purchase_items.product_id', $productIds)
            ->whereNull('purchase_items.deleted_at')
            ->whereNull('purchases.deleted_at')
            ->where('purchases.status', 2)
            ->select('purchase_items.product_id', 'purchase_items.purchase_price')
            ->orderBy('purchase_items.id', 'asc')
            ->get()
            ->groupBy('product_id');

        $productsList = collect();
        foreach ($products as $product) {
            $pItem = $purchasePriceMap->get($product->id, collect())->first();
            $tItem = $transferPriceMap->get($product->id, collect())->first();

            $unitPurchPrice = 0.0;
            if ($locationId && $tItem && (float)$tItem->purchase_price > 0) {
                $unitPurchPrice = (float) $tItem->purchase_price;
            } elseif ($pItem && (float)$pItem->purchase_price > 0) {
                $unitPurchPrice = (float) $pItem->purchase_price;
            } elseif ($tItem && (float)$tItem->purchase_price > 0) {
                $unitPurchPrice = (float) $tItem->purchase_price;
            } else {
                $unitPurchPrice = (float) ($product->purchase_price ?? 0);
            }

            $purchasePrice = $unitPurchPrice;
            $salePrice = (float) $product->sale_price;
            $sizes = collect($product->custom_sizes ?? [])->pluck('size')->map(fn($s) => (float) $s)->filter(fn($s) => $s > 0);
            $pairSize = ($product->pair_product && $sizes->count() > 0) ? (float) $sizes->max() : 1.0;
            if ($pairSize <= 0)
                $pairSize = 1.0;

            $mrpPrice = (float) (($product->mrp ?? 0) > 0 ? $product->mrp : $product->sale_price);
            if ($product->pair_product && !empty($product->custom_sizes)) {
                $maxSizeRow = collect($product->custom_sizes)->sortBy(fn($s) => (float)($s['size'] ?? 0))->last();
                if ($maxSizeRow && isset($maxSizeRow['mrp']) && (float)$maxSizeRow['mrp'] > 0) {
                    $mrpPrice = (float) $maxSizeRow['mrp'];
                }
            }

            if ($product->type === 'variable') {
                $variantStock = $product->getVariantStock();

                $parentLocStock = [];
                $hasVariantStock = false;
                foreach ($locations as $location) {
                    $locVariantSum = array_sum($variantStock[$location->id]['variants'] ?? []);
                    $locParent = (int) ($variantStock[$location->id]['parent'] ?? 0);
                    if ($locVariantSum > 0) {
                        $hasVariantStock = true;
                        $pQty = $locVariantSum;
                    } else {
                        $pQty = max(0, $locParent);
                    }
                    $parentLocStock[$location->id] = $pQty;
                }
                $parentTotal = array_sum($parentLocStock);

                if ($parentTotal <= 0) {
                    foreach ($locations as $location) {
                        $inventory = $product->inventories->firstWhere('location_id', $location->id);
                        $pQty = $inventory ? (int) $inventory->quantity : 0;
                        $parentLocStock[$location->id] = $pQty;
                    }
                    $parentTotal = array_sum($parentLocStock);
                    $hasVariantStock = false;
                }

                if ($hasVariantStock) {
                    $parentPurchaseVal = 0.0;
                    $parentMrpVal = 0.0;
                } else {
                    $effectiveTotal = $product->pair_product ? ($parentTotal / $pairSize) : (float) $parentTotal;
                    $parentPurchaseVal = $effectiveTotal * $purchasePrice;
                    $parentMrpVal = $effectiveTotal * $mrpPrice;
                }

                $variantRows = [];
                foreach ($product->variants as $v) {
                    $vLocStock = [];
                    foreach ($locations as $location) {
                        $vQty = max(0, (int) ($variantStock[$location->id]['variants'][$v->id] ?? 0));
                        $vLocStock[$location->id] = $vQty;
                    }
                    $vTotal = array_sum($vLocStock);

                    $vPurchasePrice = (float) $v->purchase_price;
                    $vSalePrice = (float) $v->sale_price;
                    $vMrpPrice = (float) (($v->mrp ?? 0) > 0 ? $v->mrp : $mrpPrice);
                    $vEffectiveTotal = $product->pair_product ? ($vTotal / $pairSize) : (float) $vTotal;

                    $attrName = $v->attributeValue->attribute->name ?? '';
                    $valName = $v->attributeValue->value ?? '';

                    $variantRows[] = [
                        'product' => $product,
                        'pair_size' => $pairSize,
                        'name' => $product->name . " ({$attrName}: {$valName})",
                        'barcode' => $v->barcode ?: $product->barcode,
                        'category' => $product->category->name ?? '-',
                        'stock' => $vLocStock,
                        'total' => $vTotal,
                        'purchase_value' => $vEffectiveTotal * $vPurchasePrice,
                        'mrp_value' => $vEffectiveTotal * $vMrpPrice,
                        'status' => $v->status,
                    ];
                }

                $productsList->push([
                    'product' => $product,
                    'pair_size' => $pairSize,
                    'name' => $product->name,
                    'barcode' => $product->barcode,
                    'category' => $product->category->name ?? '-',
                    'stock' => $parentLocStock,
                    'total' => $parentTotal,
                    'purchase_value' => $parentPurchaseVal,
                    'mrp_value' => $parentMrpVal,
                    'status' => $product->status,
                ]);

                foreach ($variantRows as $vRow) {
                    $productsList->push($vRow);
                }
            } else {
                $stock = [];
                foreach ($locations as $location) {
                    $inventory = $product->inventories->firstWhere('location_id', $location->id);
                    $sQty = $inventory ? (int) $inventory->quantity : 0;
                    $stock[$location->id] = $sQty;
                }
                $total = array_sum($stock);
                $effectiveQty = $product->pair_product ? ($total / $pairSize) : (float) $total;

                $productsList->push([
                    'product' => $product,
                    'pair_size' => $pairSize,
                    'name' => $product->name,
                    'barcode' => $product->barcode,
                    'category' => $product->category->name ?? '-',
                    'stock' => $stock,
                    'total' => $total,
                    'purchase_value' => $effectiveQty * $purchasePrice,
                    'mrp_value' => $effectiveQty * $mrpPrice,
                    'status' => $product->status,
                ]);
            }
        }

        if ($variantMatches === null) {
            if ($stockStatus === 'in') {
                $productsList = $productsList->where('total', '>', 0);
            } elseif ($stockStatus === 'low') {
                $productsList = $productsList->where('total', '>', 0)->where('total', '<=', 5);
            } elseif ($stockStatus === 'out') {
                $productsList = $productsList->where('total', '<=', 0);
            }
        } else {
            foreach ($variantMatches as $match) {
                $product = $match['product'];
                $details = [
                    'product' => $product,
                    'category' => $product->category->name ?? '-',
                ];
                if (!$match['variant_barcode_search']) {
                    $productsList->push($details + ['name' => $product->name, 'barcode' => $product->barcode, 'status' => $product->status] + $match);
                }
                foreach ($match['variants'] as $variant) {
                    $productsList->push($details + ['name' => $product->name . ' (' . $variant['name'] . ')', 'barcode' => $variant['barcode'] ?? $product->barcode] + $variant);
                }
            }
        }

        if ($productsList->isEmpty()) {
            $message = 'No data found for the selected filters. Nothing to export.';
            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 422);
            }

            return redirect()->back()->with('error', $message);
        }

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Stock Inventory');

        $headers = ['#', 'Product Name', 'Barcode', 'Category'];
        foreach ($locations as $location) {
            $headers[] = $location->name;
        }
        $headers[] = 'Total Stock';
        $headers[] = 'Purchase Value';
        $headers[] = 'MRP Value';

        $colCount = count($headers);
        $lastColLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colCount);

        $titleStyle = [
            'font' => ['bold' => true, 'size' => 13, 'color' => ['rgb' => '111827']],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical'   => Alignment::VERTICAL_CENTER,
            ],
            'fill' => [
                'fillType'   => Fill::FILL_SOLID,
                'startColor' => ['rgb' => 'F2F4F7'],
            ],
        ];

        $sheet->mergeCells('A1:' . $lastColLetter . '1');
        $sheet->setCellValue('A1', 'Stock Inventory Data');
        $sheet->getStyle('A1:' . $lastColLetter . '1')->applyFromArray($titleStyle);
        $sheet->getRowDimension(1)->setRowHeight(30);

        for ($i = 0; $i < $colCount; $i++) {
            $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1);
            $sheet->setCellValue($colLetter . '2', $headers[$i]);
        }

        // Header Styling: Bold, Grey Fill, Height
        $headerStyle = [
            'font' => [
                'bold' => true,
                'color' => ['rgb' => '1D2939'],
                'size' => 11,
            ],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => 'EAECF0'],
            ],
            'alignment' => [
                'vertical' => Alignment::VERTICAL_CENTER,
            ],
        ];
        $sheet->getStyle('A2:' . $lastColLetter . '2')->applyFromArray($headerStyle);
        $sheet->getRowDimension(2)->setRowHeight(26);

        // Data Rows
        $rowIndex = 3;

        foreach ($productsList as $idx => $item) {
            /** @var Product $prod */
            $prod = $item['product'];

            $sheet->setCellValue('A' . $rowIndex, $idx + 1);
            $sheet->setCellValue('B' . $rowIndex, $item['name']);
            $sheet->setCellValue('C' . $rowIndex, $item['barcode'] ?? '');
            $sheet->setCellValue('D' . $rowIndex, $item['category'] ?? '-');

            $colIdx = 5;
            foreach ($locations as $location) {
                $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIdx);
                $lStock = (int) ($item['stock'][$location->id] ?? 0);
                $lDisplay = $prod->formatStockDisplay($lStock, ', ');
                $sheet->setCellValue($colLetter . $rowIndex, $lDisplay);
                $colIdx++;
            }

            $totalCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIdx++);
            $purchaseValCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIdx++);
            $mrpValCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIdx++);

            $totalQty = (int) $item['total'];
            $totalDisplay = $prod->formatStockDisplay($totalQty, ', ');

            $sheet->setCellValue($totalCol . $rowIndex, $totalDisplay);
            $sheet->setCellValue($purchaseValCol . $rowIndex, '₹' . number_format($item['purchase_value'], 2));
            $sheet->setCellValue($mrpValCol . $rowIndex, '₹' . number_format($item['mrp_value'], 2));

            $sheet->getRowDimension($rowIndex)->setRowHeight(20);
            $rowIndex++;
        }

        $totals = $variantMatches === null
            ? $this->computeStockTotals(clone $query, $locations, $locationId)
            : $this->stockInventoryVariantTotals($variantMatches, $locations);

        $sheet->setCellValue('A' . $rowIndex, 'Total');

        $colIdx = 5;
        foreach ($locations as $location) {
            $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIdx);
            $locFormatted = str_replace(['<br>', '<br/>', '<br />'], ', ', $totals['location_totals'][$location->id] ?? '0 Pcs');
            $sheet->setCellValue($colLetter . $rowIndex, $locFormatted);
            $colIdx++;
        }

        $totalCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIdx++);
        $purchaseValCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIdx++);
        $mrpValCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIdx++);

        $overallFormatted = str_replace(['<br>', '<br/>', '<br />'], ', ', $totals['qty_total']);
        $sheet->setCellValue($totalCol . $rowIndex, $overallFormatted);
        $sheet->setCellValue($purchaseValCol . $rowIndex, '₹' . number_format($totals['purchase_total'], 2));
        $sheet->setCellValue($mrpValCol . $rowIndex, '₹' . number_format($totals['mrp_total'], 2));

        $sheet->getStyle('A' . $rowIndex . ':' . $lastColLetter . $rowIndex)->getFont()->setBold(true);
        $sheet->getStyle('A' . $rowIndex . ':' . $lastColLetter . $rowIndex)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('EAECF0');
        $sheet->getRowDimension($rowIndex)->setRowHeight(26);

        $lastRow = $rowIndex;

        // Thin Borders for all cells in table
        $borderStyle = [
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => 'D0D5DD'],
                ],
            ],
        ];
        $sheet->getStyle('A2:' . $lastColLetter . $lastRow)->applyFromArray($borderStyle);

        // Alignments
        $sheet->getStyle('A2:A' . $lastRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        // Auto-adjust Column Widths
        for ($i = 1; $i <= $colCount; $i++) {
            $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i);
            $sheet->getColumnDimension($colLetter)->setAutoSize(true);
        }

        ActivityLogger::log('Reports', 'export', null, null, null, 'Stock inventory report exported to Excel');

        $writer = new Xlsx($spreadsheet);
        $filename = 'stock_inventory_report_' . date('Ymd_His') . '.xlsx';

        return response()->streamDownload(function () use ($writer) {
            $writer->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'max-age=0',
        ]);
    }

    private function getImageBase64(?Product $product): string
    {
        if (!$product || !$product->primaryImage || empty($product->primaryImage->image_path)) {
            return '';
        }

        $rawPath = ltrim($product->primaryImage->image_path, '/\\');
        $cleanPath = preg_replace('#^uploads[\/]#i', '', $rawPath);

        $imgPath = public_path('uploads/' . $cleanPath);
        if (!file_exists($imgPath)) {
            $imgPath = public_path($rawPath);
        }

        if (!file_exists($imgPath) || !is_file($imgPath)) {
            return '';
        }

        $ext = strtolower(pathinfo($imgPath, PATHINFO_EXTENSION));

        // Convert WebP to PNG for DomPDF compatibility
        if ($ext === 'webp' && function_exists('imagecreatefromwebp')) {
            $im = @imagecreatefromwebp($imgPath);
            if ($im) {
                ob_start();
                imagepng($im);
                $imData = ob_get_clean();
                imagedestroy($im);
                if ($imData) {
                    return 'data:image/png;base64,' . base64_encode($imData);
                }
            }
        }

        $mime = ($ext === 'png') ? 'image/png' : (($ext === 'gif') ? 'image/gif' : 'image/jpeg');
        $fileContent = @file_get_contents($imgPath);
        if ($fileContent) {
            return 'data:' . $mime . ';base64,' . base64_encode($fileContent);
        }

        return '';
    }

    public function exportPurchasesExcel(Request $request)
    {
        $this->authorize('view purchase reports');

        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');
        $supplierId = $request->query('supplier_id');
        $isGst = $request->query('is_gst');

        $user = auth()->user();
        $query = Purchase::with(['supplier', 'items.product'])
            ->where('status', Purchase::STATUS_APPROVE)
            ->when($user->location_id && !$user->hasRole('super-admin'), function ($q) use ($user) {
                $q->whereHas('items.allocations', function ($sub) use ($user) {
                    $sub->where('location_id', $user->location_id);
                });
            });

        if ($startDate) {
            $query->whereDate('created_at', '>=', $startDate);
        }
        if ($endDate) {
            $query->whereDate('created_at', '<=', $endDate);
        }
        if ($supplierId) {
            $query->where('supplier_id', $supplierId);
        }
        if ($isGst !== null && $isGst !== '') {
            $query->where('is_gst', (bool) $isGst);
        }

        $invoices = $query->latest()->get();
        $invoiceIds = $invoices->pluck('id');

        $productPurchases = PurchaseItem::with('product')
            ->whereIn('purchase_id', $invoiceIds)
            ->selectRaw('product_id, SUM(quantity) as qty_purchased, SUM(total) as total_cost')
            ->groupBy('product_id')
            ->get()
            ->sortByDesc('qty_purchased')
            ->values();

        if ($invoices->isEmpty()) {
            return redirect()->back()->with('error', 'No data found for the selected filters. Nothing to export.');
        }

        $spreadsheet = new Spreadsheet();

        $titleStyle = [
            'font' => ['bold' => true, 'size' => 13, 'color' => ['rgb' => '111827']],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical'   => Alignment::VERTICAL_CENTER,
            ],
            'fill' => [
                'fillType'   => Fill::FILL_SOLID,
                'startColor' => ['rgb' => 'F2F4F7'],
            ],
        ];

        // Sheet 1: Purchase List
        $sheet1 = $spreadsheet->getActiveSheet();
        $sheet1->setTitle('Purchase List');

        $sheet1->mergeCells('A1:G1');
        $sheet1->setCellValue('A1', 'Purchase List Data');
        $sheet1->getStyle('A1:G1')->applyFromArray($titleStyle);
        $sheet1->getRowDimension(1)->setRowHeight(30);

        $headers1 = ['#', 'Purchase No', 'Supplier', 'Type', 'Status', 'Date', 'Total Amount'];
        $columns1 = ['A', 'B', 'C', 'D', 'E', 'F', 'G'];

        foreach ($headers1 as $colIdx => $headerText) {
            $sheet1->setCellValue($columns1[$colIdx] . '2', $headerText);
        }

        $headerStyle = [
            'font' => ['bold' => true, 'color' => ['rgb' => '1D2939'], 'size' => 11],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EAECF0']],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ];
        $sheet1->getStyle('A2:G2')->applyFromArray($headerStyle);
        $sheet1->getRowDimension(2)->setRowHeight(26);

        $purchaseStatuses = [1 => 'Pending', 2 => 'Approve', 3 => 'Rejected'];
        $rowIndex = 3;
        $totalAmountSum = 0;

        foreach ($invoices as $idx => $invoice) {
            $statusLabel = $purchaseStatuses[$invoice->status] ?? 'Unknown';
            $typeLabel = $invoice->is_gst ? 'GST' : 'Non GST';
            $amount = (float) $invoice->total_amount;
            $totalAmountSum += $amount;

            $sheet1->setCellValue('A' . $rowIndex, $idx + 1);
            $sheet1->setCellValue('B' . $rowIndex, $invoice->invoice_no);
            $sheet1->setCellValue('C' . $rowIndex, $invoice->supplier->name ?? 'Unknown');
            $sheet1->setCellValue('D' . $rowIndex, $typeLabel);
            $sheet1->setCellValue('E' . $rowIndex, $statusLabel);
            $sheet1->setCellValue('F' . $rowIndex, $invoice->created_at->format('d-m-Y h:i A'));
            $sheet1->setCellValue('G' . $rowIndex, '₹' . number_format($amount, 2));

            $sheet1->getRowDimension($rowIndex)->setRowHeight(20);
            $rowIndex++;
        }

        // Totals Row
        $sheet1->setCellValue('A' . $rowIndex, 'Total');
        $sheet1->setCellValue('G' . $rowIndex, '₹' . number_format($totalAmountSum, 2));
        $sheet1->getStyle('A' . $rowIndex . ':G' . $rowIndex)->getFont()->setBold(true);
        $sheet1->getRowDimension($rowIndex)->setRowHeight(22);

        $borderStyle = [
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => 'D0D5DD'],
                ],
            ],
        ];
        $sheet1->getStyle('A2:G' . $rowIndex)->applyFromArray($borderStyle);
        $sheet1->getStyle('A2:A' . $rowIndex)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet1->getStyle('D2:F' . $rowIndex)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet1->getStyle('G2:G' . $rowIndex)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

        foreach ($columns1 as $colLetter) {
            $sheet1->getColumnDimension($colLetter)->setAutoSize(true);
        }

        // Sheet 2: Top Purchased Products
        $sheet2 = $spreadsheet->createSheet();
        $sheet2->setTitle('Top Purchased Products');

        $sheet2->mergeCells('A1:E1');
        $sheet2->setCellValue('A1', 'Top Purchased Products Data');
        $sheet2->getStyle('A1:E1')->applyFromArray($titleStyle);
        $sheet2->getRowDimension(1)->setRowHeight(30);

        $headers2 = ['#', 'Product Name', 'Barcode', 'Qty Purchased', 'Total Cost'];
        $columns2 = ['A', 'B', 'C', 'D', 'E'];

        foreach ($headers2 as $colIdx => $headerText) {
            $sheet2->setCellValue($columns2[$colIdx] . '2', $headerText);
        }
        $sheet2->getStyle('A2:E2')->applyFromArray($headerStyle);
        $sheet2->getRowDimension(2)->setRowHeight(26);

        $rowIndex2 = 3;
        $totalQtySum = 0;
        $totalCostSum = 0;

        foreach ($productPurchases as $idx => $item) {
            $qty = (int) $item->qty_purchased;
            $cost = (float) $item->total_cost;
            $totalQtySum += $qty;
            $totalCostSum += $cost;

            $sheet2->setCellValue('A' . $rowIndex2, $idx + 1);
            $sheet2->setCellValue('B' . $rowIndex2, $item->product->name ?? 'Unknown');
            $sheet2->setCellValue('C' . $rowIndex2, $item->product->barcode ?? '-');
            $sheet2->setCellValue('D' . $rowIndex2, $qty);
            $sheet2->setCellValue('E' . $rowIndex2, '₹' . number_format($cost, 2));

            $sheet2->getRowDimension($rowIndex2)->setRowHeight(20);
            $rowIndex2++;
        }

        // Totals Row for Sheet 2
        $sheet2->setCellValue('A' . $rowIndex2, 'Total');
        $sheet2->setCellValue('D' . $rowIndex2, $totalQtySum);
        $sheet2->setCellValue('E' . $rowIndex2, '₹' . number_format($totalCostSum, 2));
        $sheet2->getStyle('A' . $rowIndex2 . ':E' . $rowIndex2)->getFont()->setBold(true);
        $sheet2->getRowDimension($rowIndex2)->setRowHeight(22);

        $sheet2->getStyle('A2:E' . $rowIndex2)->applyFromArray($borderStyle);
        $sheet2->getStyle('A2:A' . $rowIndex2)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet2->getStyle('C2:C' . $rowIndex2)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet2->getStyle('D2:D' . $rowIndex2)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $sheet2->getStyle('E2:E' . $rowIndex2)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

        foreach ($columns2 as $colLetter) {
            $sheet2->getColumnDimension($colLetter)->setAutoSize(true);
        }

        $spreadsheet->setActiveSheetIndex(0);

        ActivityLogger::log('Reports', 'export', null, null, null, 'Purchases report exported to Excel');

        $writer = new Xlsx($spreadsheet);
        $filename = 'purchases_report_' . date('Ymd_His') . '.xlsx';

        return response()->streamDownload(function () use ($writer) {
            $writer->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'max-age=0',
        ]);
    }

    public function exportSalesExcel(Request $request)
    {
        $this->authorize('view sale reports');

        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');
        $locationId = $request->query('location_id');
        $source = $request->query('source');
        $paymentStatus = $request->query('payment_status');
        $paymentMethod = $request->query('payment_method');
        $customerId = $request->query('customer_id');
        $gst_bill = $request->query('is_gst');

        $user = auth()->user();

        $query = Order::with(['customer', 'location', 'items.product'])
            ->where('order_type', 'sale')
            ->whereIn('status', [
                Order::STATUS_APPROVE,
                Order::STATUS_SHIPPED,
                Order::STATUS_OUT_FOR_DELIVERY,
                Order::STATUS_DELIVERED,
            ])
            ->when($user->location_id && !$user->hasRole('super-admin'), function ($q) use ($user) {
                $q->where('location_id', $user->location_id);
            });

        if ($startDate) {
            $query->whereDate('created_at', '>=', $startDate);
        }
        if ($endDate) {
            $query->whereDate('created_at', '<=', $endDate);
        }
        if ($locationId) {
            $query->where('location_id', $locationId);
        }
        if ($source) {
            $query->where('source', $source);
        }
        if ($paymentStatus) {
            $query->where('payment_status', $paymentStatus);
        }
        if ($gst_bill !== null && $gst_bill !== '') {
            $query->where('is_gst', $gst_bill ? 1 : 0);
        }
        if ($paymentMethod) {
            if ($paymentMethod === 'online') {
                $query->whereIn('payment_method', ['online', 'razorpay']);
            } else {
                $query->where('payment_method', $paymentMethod);
            }
        }
        if ($customerId) {
            $query->where('customer_id', $customerId);
        }

        $orders = $query->latest()->get();
        $orderIds = $orders->pluck('id');

        $productSales = OrderItem::with('product')
            ->whereIn('order_id', $orderIds)
            ->selectRaw('product_id, SUM(quantity) as qty_sold, SUM(total) as total_revenue')
            ->groupBy('product_id')
            ->get()
            ->sortByDesc('qty_sold')
            ->values();

        if ($orders->isEmpty()) {
            return redirect()->back()->with('error', 'No data found for the selected filters. Nothing to export.');
        }

        $spreadsheet = new Spreadsheet();

        $titleStyle = [
            'font' => ['bold' => true, 'size' => 13, 'color' => ['rgb' => '111827']],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical'   => Alignment::VERTICAL_CENTER,
            ],
            'fill' => [
                'fillType'   => Fill::FILL_SOLID,
                'startColor' => ['rgb' => 'F2F4F7'],
            ],
        ];

        // Sheet 1: Orders List
        $sheet1 = $spreadsheet->getActiveSheet();
        $sheet1->setTitle('Orders List');

        $sheet1->mergeCells('A1:J1');
        $sheet1->setCellValue('A1', 'Sales Orders List Data');
        $sheet1->getStyle('A1:J1')->applyFromArray($titleStyle);
        $sheet1->getRowDimension(1)->setRowHeight(30);

        $headers1 = ['#', 'Order No', 'Customer', 'Location', 'Payment Status', 'Payment Method', 'Date', 'Cash Amount', 'Online Amount', 'Total Amount'];
        $columns1 = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J'];

        foreach ($headers1 as $colIdx => $headerText) {
            $sheet1->setCellValue($columns1[$colIdx] . '2', $headerText);
        }

        $headerStyle = [
            'font' => ['bold' => true, 'color' => ['rgb' => '1D2939'], 'size' => 11],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EAECF0']],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ];
        $sheet1->getStyle('A2:J2')->applyFromArray($headerStyle);
        $sheet1->getRowDimension(2)->setRowHeight(26);

        $paymentStatuses = [1 => 'Pending', 2 => 'Paid', 3 => 'Partially Paid'];
        $rowIndex = 3;
        $totalCashSum = 0;
        $totalOnlineSum = 0;
        $totalFinalAmountSum = 0;

        foreach ($orders as $idx => $order) {
            $payStatusLabel = $paymentStatuses[$order->payment_status] ?? 'Pending';
            
            $methodStr = strtolower((string) $order->payment_method);
            if ($methodStr === 'online_cash' || $methodStr === 'cash_online') {
                $payMethodLabel = 'Online + Cash';
            } elseif ($methodStr === 'cash') {
                $payMethodLabel = 'Cash';
            } elseif ($methodStr === 'online') {
                $payMethodLabel = 'Online';
            } else {
                $payMethodLabel = ucfirst(str_replace('_', ' ', $methodStr));
            }

            $cashAmt = (float) ($order->paid_cash_amount ?? 0);
            $onlineAmt = (float) ($order->paid_online_amount ?? 0);
            $finalAmount = (float) $order->final_amount;

            if ($cashAmt == 0 && $onlineAmt == 0 && $finalAmount > 0) {
                if ($methodStr === 'cash') {
                    $cashAmt = $finalAmount;
                } elseif ($methodStr === 'online') {
                    $onlineAmt = $finalAmount;
                }
            }

            $totalCashSum += $cashAmt;
            $totalOnlineSum += $onlineAmt;
            $totalFinalAmountSum += $finalAmount;

            $sheet1->setCellValue('A' . $rowIndex, $idx + 1);
            $sheet1->setCellValue('B' . $rowIndex, $order->order_no);
            $sheet1->setCellValue('C' . $rowIndex, $order->customer->name ?? 'Walk-in');
            $sheet1->setCellValue('D' . $rowIndex, $order->location->name ?? '-');
            $sheet1->setCellValue('E' . $rowIndex, $payStatusLabel);
            $sheet1->setCellValue('F' . $rowIndex, $payMethodLabel);
            $sheet1->setCellValue('G' . $rowIndex, $order->created_at->format('d-m-Y h:i A'));
            $sheet1->setCellValue('H' . $rowIndex, '₹' . number_format($cashAmt, 2));
            $sheet1->setCellValue('I' . $rowIndex, '₹' . number_format($onlineAmt, 2));
            $sheet1->setCellValue('J' . $rowIndex, '₹' . number_format($finalAmount, 2));

            $sheet1->getRowDimension($rowIndex)->setRowHeight(20);
            $rowIndex++;
        }

        // Totals Row
        $sheet1->setCellValue('A' . $rowIndex, 'Total');
        $sheet1->setCellValue('H' . $rowIndex, '₹' . number_format($totalCashSum, 2));
        $sheet1->setCellValue('I' . $rowIndex, '₹' . number_format($totalOnlineSum, 2));
        $sheet1->setCellValue('J' . $rowIndex, '₹' . number_format($totalFinalAmountSum, 2));
        $sheet1->getStyle('A' . $rowIndex . ':J' . $rowIndex)->getFont()->setBold(true);
        $sheet1->getRowDimension($rowIndex)->setRowHeight(22);

        $borderStyle = [
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => 'D0D5DD'],
                ],
            ],
        ];
        $sheet1->getStyle('A2:J' . $rowIndex)->applyFromArray($borderStyle);
        $sheet1->getStyle('A2:A' . $rowIndex)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet1->getStyle('E2:G' . $rowIndex)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet1->getStyle('H2:J' . $rowIndex)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

        foreach ($columns1 as $colLetter) {
            $sheet1->getColumnDimension($colLetter)->setAutoSize(true);
        }

        // Sheet 2: Top Selling Products
        $sheet2 = $spreadsheet->createSheet();
        $sheet2->setTitle('Top Selling Products');

        $sheet2->mergeCells('A1:E1');
        $sheet2->setCellValue('A1', 'Top Selling Products Data');
        $sheet2->getStyle('A1:E1')->applyFromArray($titleStyle);
        $sheet2->getRowDimension(1)->setRowHeight(30);

        $headers2 = ['#', 'Product Name', 'Barcode', 'Qty Sold', 'Total Revenue'];
        $columns2 = ['A', 'B', 'C', 'D', 'E'];

        foreach ($headers2 as $colIdx => $headerText) {
            $sheet2->setCellValue($columns2[$colIdx] . '2', $headerText);
        }
        $sheet2->getStyle('A2:E2')->applyFromArray($headerStyle);
        $sheet2->getRowDimension(2)->setRowHeight(26);

        $rowIndex2 = 3;
        $totalQtySoldSum = 0;
        $totalRevenueSum = 0;

        foreach ($productSales as $idx => $item) {
            $qty = (int) $item->qty_sold;
            $rev = (float) $item->total_revenue;
            $totalQtySoldSum += $qty;
            $totalRevenueSum += $rev;

            $sheet2->setCellValue('A' . $rowIndex2, $idx + 1);
            $sheet2->setCellValue('B' . $rowIndex2, $item->product->name ?? 'Unknown');
            $sheet2->setCellValue('C' . $rowIndex2, $item->product->barcode ?? '-');
            $sheet2->setCellValue('D' . $rowIndex2, $qty);
            $sheet2->setCellValue('E' . $rowIndex2, '₹' . number_format($rev, 2));

            $sheet2->getRowDimension($rowIndex2)->setRowHeight(20);
            $rowIndex2++;
        }

        // Totals Row for Sheet 2
        $sheet2->setCellValue('A' . $rowIndex2, 'Total');
        $sheet2->setCellValue('D' . $rowIndex2, $totalQtySoldSum);
        $sheet2->setCellValue('E' . $rowIndex2, '₹' . number_format($totalRevenueSum, 2));
        $sheet2->getStyle('A' . $rowIndex2 . ':E' . $rowIndex2)->getFont()->setBold(true);
        $sheet2->getRowDimension($rowIndex2)->setRowHeight(22);

        $sheet2->getStyle('A2:E' . $rowIndex2)->applyFromArray($borderStyle);
        $sheet2->getStyle('A2:A' . $rowIndex2)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet2->getStyle('C2:C' . $rowIndex2)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet2->getStyle('D2:D' . $rowIndex2)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $sheet2->getStyle('E2:E' . $rowIndex2)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

        foreach ($columns2 as $colLetter) {
            $sheet2->getColumnDimension($colLetter)->setAutoSize(true);
        }

        $spreadsheet->setActiveSheetIndex(0);

        ActivityLogger::log('Reports', 'export', null, null, null, 'Sales report exported to Excel');

        $writer = new Xlsx($spreadsheet);
        $filename = 'sales_report_' . date('Ymd_His') . '.xlsx';

        return response()->streamDownload(function () use ($writer) {
            $writer->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'max-age=0',
        ]);
    }

    public function exportGstJson(Request $request)
    {
        $this->authorize('view sale reports');

        $monthInput = $request->query('month');
        if ($monthInput && preg_match('/^(\d{4})-(\d{2})$/', $monthInput, $m)) {
            $year = (int) $m[1];
            $month = (int) $m[2];
        } elseif ($monthInput && preg_match('/^(\d{2})-(\d{4})$/', $monthInput, $m)) {
            $month = (int) $m[1];
            $year = (int) $m[2];
        } else {
            $month = (int) now()->format('m');
            $year = (int) now()->format('Y');
        }

        $fp = sprintf('%02d%04d', $month, $year);

        $companyGstin = Location::whereNotNull('gst_number')
            ->where('gst_number', '!=', '')
            ->value('gst_number') ?? '24SCOPS0159A1ZB';
        $companyGstin = strtoupper(trim($companyGstin));
        if (!$companyGstin) {
            $companyGstin = '24SCOPS0159A1ZB';
        }

        $businessStateCode = (strlen($companyGstin) >= 2 && is_numeric(substr($companyGstin, 0, 2)))
            ? substr($companyGstin, 0, 2)
            : '24';

        $defaultGstRate = (float) \App\Models\Setting::getValue('purchase_gst_rate', 3);
        if ($defaultGstRate <= 0) {
            $defaultGstRate = 3.0;
        }

        $user = auth()->user();
        $userLocationId = ($user->location_id && !$user->hasRole('super-admin')) ? $user->location_id : null;

        $ordersQuery = Order::with(['customer', 'items.product', 'items.variant'])
            ->where('order_type', 'sale')
            ->where('is_gst', 1)
            ->whereIn('status', [
                Order::STATUS_APPROVE,
                Order::STATUS_SHIPPED,
                Order::STATUS_OUT_FOR_DELIVERY,
                Order::STATUS_DELIVERED
            ])
            ->whereYear('created_at', $year)
            ->whereMonth('created_at', $month);

        if ($userLocationId) {
            $ordersQuery->where('location_id', $userLocationId);
        }

        $orders = $ordersQuery->orderBy('created_at', 'asc')->get();

        if ($orders->isEmpty()) {
            if (request()->wantsJson() || request()->ajax()) {
                return response()->json([
                    'status' => false,
                    'message' => 'No GST sales records found for the selected period.'
                ], 404);
            }
            return redirect()->back()->with('error', 'No GST sales records found for the selected period.');
        }

        $allMonthOrdersQuery = Order::where('order_type', 'sale')
            ->where('is_gst', 1)
            ->whereIn('status', [
                Order::STATUS_APPROVE,
                Order::STATUS_SHIPPED,
                Order::STATUS_OUT_FOR_DELIVERY,
                Order::STATUS_DELIVERED
            ])
            ->whereYear('created_at', $year)
            ->whereMonth('created_at', $month);

        if ($userLocationId) {
            $allMonthOrdersQuery->where('location_id', $userLocationId);
        }

        $allMonthOrders = $allMonthOrdersQuery->orderBy('id', 'asc')->get();

        $b2bOrders = $orders->filter(function ($order) {
            return $order->customer
                && !empty(trim($order->customer->gst_no ?? ''));
        })->values();

        $b2cOrders = $orders->filter(function ($order) {
            return !$order->customer
                || empty(trim($order->customer->gst_no ?? ''));
        })->values();

        $getStateCode = function ($order) use ($businessStateCode) {
            if ($order->customer && !empty(trim($order->customer->gst_no ?? ''))) {
                $gstNo = strtoupper(trim($order->customer->gst_no));
                if (strlen($gstNo) >= 2 && is_numeric(substr($gstNo, 0, 2))) {
                    return substr($gstNo, 0, 2);
                }
            }
            return $businessStateCode;
        };

        $b2bGrouped = [];

        foreach ($b2bOrders as $order) {
            $gstNo = strtoupper(trim($order->customer->gst_no));
            $pos = $getStateCode($order);
            $isInterState = ($pos !== $businessStateCode);

            $orderFinalAmount = (float) round((float) $order->final_amount, 2);
            $orderTax = (float) $order->tax_amount;
            $orderItemTotal = (float) $order->items->sum('total');

            $orderIamt = $isInterState ? $orderTax : 0.0;
            $orderCamt = $isInterState ? 0.0 : (float) round($orderTax / 2, 2);
            $orderSamt = $isInterState ? 0.0 : (float) round($orderTax / 2, 2);

            $items = [];
            $invoiceTaxableValue = 0.0;
            $invoiceTaxAmount = 0.0;
            $itemNum = 1;
            $itemsCount = $order->items->count();
            $runningIamt = 0.0;
            $runningCamt = 0.0;
            $runningSamt = 0.0;

            foreach ($order->items as $idx => $item) {
                $itemTotal = (float) $item->total;

                if ($itemTotal <= 0) {
                    continue;
                }

                $taxRate = $defaultGstRate;
                $itemTaxable = (float) round($itemTotal, 2);
                $isLastItem = ($idx === $itemsCount - 1);

                if ($isInterState) {
                    if ($orderTax > 0 && $orderItemTotal > 0) {
                        $iamt = $isLastItem
                            ? (float) round($orderIamt - $runningIamt, 2)
                            : (float) round(($itemTotal / $orderItemTotal) * $orderIamt, 2);
                    } else {
                        $iamt = (float) round($itemTaxable * ($taxRate / 100), 2);
                    }
                    $runningIamt += $iamt;
                    $camt = 0.0;
                    $samt = 0.0;
                    $taxAmt = $iamt;
                } else {
                    if ($orderTax > 0 && $orderItemTotal > 0) {
                        $camt = $isLastItem
                            ? (float) round($orderCamt - $runningCamt, 2)
                            : (float) round(($itemTotal / $orderItemTotal) * $orderCamt, 2);
                        $samt = $isLastItem
                            ? (float) round($orderSamt - $runningSamt, 2)
                            : (float) round(($itemTotal / $orderItemTotal) * $orderSamt, 2);
                    } else {
                        $halfTax = (float) round($itemTaxable * (($taxRate / 2) / 100), 2);
                        $camt = $halfTax;
                        $samt = $halfTax;
                    }
                    $runningCamt += $camt;
                    $runningSamt += $samt;
                    $iamt = 0.0;
                    $taxAmt = (float) round($camt + $samt, 2);
                }

                $invoiceTaxableValue += $itemTaxable;
                $invoiceTaxAmount += $taxAmt;

                $itmDet = [
                    'txval' => $itemTaxable,
                    'rt' => (float) $taxRate
                ];

                if ($isInterState) {
                    $itmDet['iamt'] = $iamt;
                    $itmDet['csamt'] = 0.0;
                } else {
                    $itmDet['camt'] = $camt;
                    $itmDet['samt'] = $samt;
                    $itmDet['csamt'] = 0.0;
                }

                $items[] = [
                    'num' => $itemNum++,
                    'itm_det' => $itmDet
                ];
            }

            if (empty($items)) {
                continue;
            }

            $invoiceValue = (float) round($orderFinalAmount > 0 ? $orderFinalAmount : ($invoiceTaxableValue + $invoiceTaxAmount), 2);

            if (!isset($b2bGrouped[$gstNo])) {
                $b2bGrouped[$gstNo] = [
                    'ctin' => $gstNo,
                    'inv' => []
                ];
            }

            $b2bGrouped[$gstNo]['inv'][] = [
                'inum' => (string) $order->order_no,
                'idt' => $order->created_at->format('d-m-Y'),
                'val' => $invoiceValue,
                'pos' => $pos,
                'rchrg' => 'N',
                'inv_typ' => 'R',
                'itms' => $items
            ];
        }

        $b2bList = array_values($b2bGrouped);

        $b2cGrouped = [];

        foreach ($b2cOrders as $order) {
            $pos = $getStateCode($order);
            $splyTy = ($pos === $businessStateCode) ? 'INTRA' : 'INTER';

            $totalAmount = (float) round((float) $order->final_amount, 2);

            if ($totalAmount <= 0) {
                continue;
            }

            $taxRate = $defaultGstRate;
            $isInterState = ($splyTy === 'INTER');

            if ($isInterState) {
                $iamt = (float) round($totalAmount * ($taxRate / 100), 2);
                $camt = 0.0;
                $samt = 0.0;
                $taxableValue = (float) round($totalAmount - $iamt, 2);
            } else {
                $halfRate = $taxRate / 2;
                $camt = (float) round($totalAmount * ($halfRate / 100), 2);
                $samt = (float) round($totalAmount * ($halfRate / 100), 2);
                $iamt = 0.0;
                $taxableValue = (float) round($totalAmount - ($camt + $samt), 2);
            }

            $key = $splyTy . '_' . $pos . '_' . number_format($taxRate, 4, '.', '');

            if (!isset($b2cGrouped[$key])) {
                $b2cGrouped[$key] = [
                    'sply_ty' => $splyTy,
                    'pos' => $pos,
                    'typ' => 'OE',
                    'txval' => 0.0,
                    'rt' => (float) $taxRate,
                    'camt' => 0.0,
                    'samt' => 0.0,
                    'iamt' => 0.0,
                    'csamt' => 0.0
                ];
            }

            $b2cGrouped[$key]['txval'] = (float) round($b2cGrouped[$key]['txval'] + $taxableValue, 2);
            $b2cGrouped[$key]['camt'] = (float) round($b2cGrouped[$key]['camt'] + $camt, 2);
            $b2cGrouped[$key]['samt'] = (float) round($b2cGrouped[$key]['samt'] + $samt, 2);
            $b2cGrouped[$key]['iamt'] = (float) round($b2cGrouped[$key]['iamt'] + $iamt, 2);
        }

        $b2cList = array_values($b2cGrouped);

        $buildHsn = function ($ordersList) use ($getStateCode, $businessStateCode, $defaultGstRate) {
            $hsnGrouped = [];

            foreach ($ordersList as $order) {
                $pos = $getStateCode($order);
                $isInterState = ($pos !== $businessStateCode);
                $taxRate = $defaultGstRate;
                $isB2b = !empty($order->customer?->gst_no);

                $orderFinalAmount = (float) round((float) $order->final_amount, 2);
                $orderItemTotal = (float) $order->items->sum('total');

                if ($orderItemTotal <= 0) {
                    continue;
                }

                $orderTax = (float) $order->tax_amount;
                $orderIamt = $isInterState ? $orderTax : 0.0;
                $orderCamt = $isInterState ? 0.0 : (float) round($orderTax / 2, 2);
                $orderSamt = $isInterState ? 0.0 : (float) round($orderTax / 2, 2);

                $runningIamt = 0.0;
                $runningCamt = 0.0;
                $runningSamt = 0.0;
                $itemsCount = $order->items->count();

                foreach ($order->items as $idx => $item) {
                    $product = $item->product;

                    $hsnCode = !empty($product?->hsn)
                        ? (string) $product->hsn
                        : (!empty($product?->hsn_code) ? (string) $product->hsn_code : '7117');

                    $uqc = !empty($product?->uqc)
                        ? (string) $product->uqc
                        : 'UNT';

                    $qty = (float) $item->quantity;
                    $itemTotal = (float) $item->total;

                    if ($itemTotal <= 0) {
                        continue;
                    }

                    $isLastItem = ($idx === $itemsCount - 1);

                    if ($isB2b) {
                        $itemTaxableValue = (float) round($itemTotal, 2);
                        if ($isInterState) {
                            if ($orderTax > 0 && $orderItemTotal > 0) {
                                $iamt = $isLastItem
                                    ? (float) round($orderIamt - $runningIamt, 2)
                                    : (float) round(($itemTotal / $orderItemTotal) * $orderIamt, 2);
                            } else {
                                $iamt = (float) round($itemTaxableValue * ($taxRate / 100), 2);
                            }
                            $runningIamt += $iamt;
                            $camt = 0.0;
                            $samt = 0.0;
                        } else {
                            if ($orderTax > 0 && $orderItemTotal > 0) {
                                $camt = $isLastItem
                                    ? (float) round($orderCamt - $runningCamt, 2)
                                    : (float) round(($itemTotal / $orderItemTotal) * $orderCamt, 2);
                                $samt = $isLastItem
                                    ? (float) round($orderSamt - $runningSamt, 2)
                                    : (float) round(($itemTotal / $orderItemTotal) * $orderSamt, 2);
                            } else {
                                $halfTax = (float) round($itemTaxableValue * (($taxRate / 2) / 100), 2);
                                $camt = $halfTax;
                                $samt = $halfTax;
                            }
                            $runningCamt += $camt;
                            $runningSamt += $samt;
                            $iamt = 0.0;
                        }
                    } else {
                        $itemTotalAmount = $orderItemTotal > 0
                            ? (float) round(($itemTotal / $orderItemTotal) * $orderFinalAmount, 2)
                            : (float) round($itemTotal, 2);

                        if ($isInterState) {
                            $iamt = (float) round($itemTotalAmount * ($taxRate / 100), 2);
                            $camt = 0.0;
                            $samt = 0.0;
                            $itemTaxableValue = (float) round($itemTotalAmount - $iamt, 2);
                        } else {
                            $halfRate = $taxRate / 2;
                            $camt = (float) round($itemTotalAmount * ($halfRate / 100), 2);
                            $samt = (float) round($itemTotalAmount * ($halfRate / 100), 2);
                            $iamt = 0.0;
                            $itemTaxableValue = (float) round($itemTotalAmount - ($camt + $samt), 2);
                        }
                    }

                    $key = $hsnCode . '_' . $uqc . '_' . number_format($taxRate, 2, '.', '');

                    if (!isset($hsnGrouped[$key])) {
                        $hsnGrouped[$key] = [
                            'hsn_sc' => $hsnCode,
                            'uqc' => $uqc,
                            'qty' => 0.0,
                            'txval' => 0.0,
                            'iamt' => 0.0,
                            'camt' => 0.0,
                            'samt' => 0.0,
                            'csamt' => 0.0,
                            'rt' => (float) $taxRate
                        ];
                    }

                    $hsnGrouped[$key]['qty'] += $qty;
                    $hsnGrouped[$key]['txval'] = (float) round($hsnGrouped[$key]['txval'] + $itemTaxableValue, 2);
                    $hsnGrouped[$key]['iamt'] = (float) round($hsnGrouped[$key]['iamt'] + $iamt, 2);
                    $hsnGrouped[$key]['camt'] = (float) round($hsnGrouped[$key]['camt'] + $camt, 2);
                    $hsnGrouped[$key]['samt'] = (float) round($hsnGrouped[$key]['samt'] + $samt, 2);
                }
            }

            $result = [];
            $num = 1;

            foreach ($hsnGrouped as $row) {
                $result[] = [
                    'num' => $num++,
                    'hsn_sc' => $row['hsn_sc'],
                    'uqc' => $row['uqc'],
                    'qty' => (float) $row['qty'],
                    'txval' => (float) $row['txval'],
                    'iamt' => (float) $row['iamt'],
                    'camt' => (float) $row['camt'],
                    'samt' => (float) $row['samt'],
                    'csamt' => 0.0,
                    'rt' => (float) $row['rt'],
                ];
            }

            return $result;
        };

        $hsnB2b = $buildHsn($b2bOrders);
        $hsnB2c = $buildHsn($b2cOrders);

        $docsList = [];

        if ($allMonthOrders->isNotEmpty()) {
            $groupedByPrefix = [];

            foreach ($allMonthOrders as $ord) {
                $no = (string) $ord->order_no;
                preg_match('/^([A-Za-z_-]*)(.*)$/', $no, $matches);
                $prefix = $matches[1] ?? 'ORD';
                $groupedByPrefix[$prefix][] = $ord;
            }

            $docNum = 1;

            foreach ($groupedByPrefix as $prefix => $ordersInGroup) {
                $sortedGroup = collect($ordersInGroup)->sortBy(function ($ord) {
                    return (int) preg_replace('/\D/', '', (string) $ord->order_no);
                })->values();

                $fromOrd = $sortedGroup[0]->order_no;
                $toOrd = $sortedGroup[count($sortedGroup) - 1]->order_no;
                $totnum = count($sortedGroup);
                $fromNumber = (int) preg_replace('/\D/', '', (string) $fromOrd);
                $toNumber = (int) preg_replace('/\D/', '', (string) $toOrd);
                $totnum = $toNumber - $fromNumber;
                $cancel = $sortedGroup->where('status', Order::STATUS_CANCELLED)->count();
                if ($fromNumber === $toNumber) {
                    $totnum = 1;
                } else {
                    $totnum = $toNumber - $fromNumber;
                }
                $netIssue = $totnum - $cancel;

                $docsList[] = [
                    'num' => $docNum++,
                    'from' => $fromOrd,
                    'to' => $toOrd,
                    'totnum' => $totnum,
                    'cancel' => $cancel,
                    'net_issue' => $netIssue,
                ];
            }
        }

        $docIssue = [
            'doc_det' => [
                [
                    'doc_num' => 1,
                    'doc_typ' => 'Invoices for outward supply',
                    'docs' => $docsList
                ]
            ]
        ];

        $jsonPayload = [
            'gstin' => $companyGstin,
            'fp' => $fp,
            'b2b' => $b2bList,
            'b2cs' => $b2cList,
            'hsn' => [
                'hsn_b2b' => $hsnB2b,
                'hsn_b2c' => $hsnB2c,
            ],
            'doc_issue' => $docIssue
        ];

        ActivityLogger::log('Reports', 'export', null, null, null, 'GSTR-1 JSON exported for period ' . $fp);

        $monthInt = (int) $month;
        $startYear = $monthInt >= 4 ? (int) $year : ((int) $year - 1);
        $endYear = $startYear + 1;
        $filename = 'CHETAN IMITATION_' . $startYear . ' - ' . $endYear . '_' . $monthInt . '.json';

        $jsonContent = json_encode(
            $jsonPayload,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
        );

        return response()->streamDownload(function () use ($jsonContent) {
            echo $jsonContent;
        }, $filename, [
            'Content-Type' => 'application/json',
            'Cache-Control' => 'max-age=0',
        ]);
    }

    // ───────────────────────────────────────────────────────
    //  PAYMENT REPORT
    // ───────────────────────────────────────────────────────
    public function payments(Request $request)
    {
        $this->authorize('view payment reports');

        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');
        $locationId = $request->query('location_id');
        $source = $request->query('source');
        $paymentMethod = $request->query('payment_method');
        $paymentStatus = $request->query('payment_status');

        $user = auth()->user();
        $isSuperAdmin = $user->hasRole('super-admin');

        if ($user->location_id && !$isSuperAdmin) {
            $locations = Location::where('id', $user->location_id)->get();
            $locationId = $user->location_id;
        } else {
            $locations = Location::where('status', 1)->orderBy('name')->get();
        }

        $applyCommonFilters = function ($q) use ($user, $isSuperAdmin, $locationId, $startDate, $endDate, $source, $paymentMethod) {
            if ($user->location_id && !$isSuperAdmin) {
                $q->where('location_id', $user->location_id);
            } elseif ($locationId) {
                $q->where('location_id', $locationId);
            }

            if ($startDate) {
                $q->whereDate('created_at', '>=', $startDate);
            }
            if ($endDate) {
                $q->whereDate('created_at', '<=', $endDate);
            }
            if ($source) {
                $q->where('source', $source);
            }
            if ($paymentMethod) {
                if ($paymentMethod === 'online') {
                    $q->whereIn('payment_method', ['online', 'razorpay']);
                } else {
                    $q->where('payment_method', $paymentMethod);
                }
            }

            return $q;
        };

        $query = Order::with(['customer', 'payment'])
            ->where('order_type', 'sale')
            ->whereIn('status', [
                Order::STATUS_APPROVE,
                Order::STATUS_SHIPPED,
                Order::STATUS_OUT_FOR_DELIVERY,
                Order::STATUS_DELIVERED,
            ]);
        $applyCommonFilters($query);

        if ($paymentStatus) {
            $query->where('payment_status', $paymentStatus);
        }

        $orders = $query->latest()->get();

        $totalAmount = (float) $orders->sum('final_amount');
        $totalCount = $orders->count();
        $avgAmount = $totalCount > 0 ? $totalAmount / $totalCount : 0.0;

        $pendingOrders = $orders->where('payment_status', Order::PAYMENT_STATUS_PENDING);
        $pendingFullAmount = (float) $pendingOrders->sum('final_amount');

        $partialOrders = $orders->where('payment_status', Order::PAYMENT_STATUS_PARTIAL);
        $partialDueAmount = (float) $partialOrders->sum(function ($order) {
            $paid = (float) ($order->paid_cash_amount ?? 0) + (float) ($order->paid_online_amount ?? 0);
            return max(0, (float) $order->final_amount - $paid);
        });

        $pendingAmount = $pendingFullAmount + $partialDueAmount;
        $pendingCount = $pendingOrders->count() + $partialOrders->count();

        $refundQuery = Order::with(['customer', 'payment', 'cancellationRequest'])
            ->where('order_type', 'sale')
            ->where('status', Order::STATUS_CANCELLED)
            ->whereHas('cancellationRequest', function ($q) {
                $q
                    ->where('status', \App\Models\OrderCancellationRequest::STATUS_APPROVED)
                    ->where('refund_amount', '>', 0);
            });
        $applyCommonFilters($refundQuery);

        $refundedOrders = $refundQuery->latest()->get();
        $refundAmount = (float) $refundedOrders->sum(fn($order) => (float) $order->cancellationRequest->refund_amount);
        $refundCount = $refundedOrders->count();

        $normalizePaymentMethod = function (?string $method): string {
            return match ($method) {
                'razorpay' => 'online',
                'cod' => 'cod',
                'cash' => 'cash',
                'online' => 'online',
                'online_cash' => 'online_cash',
                null, '' => 'pending',
                default => (string) $method,
            };
        };

        $paymentMethodLabel = function (?string $method) use ($normalizePaymentMethod): string {
            return match ($normalizePaymentMethod($method)) {
                'cod' => 'COD',
                'online' => 'Online',
                'cash' => 'Cash',
                'online_cash' => 'Cash + Online',
                'pending' => 'Pending',
                default => ucwords(str_replace('_', ' ', (string) $method)),
            };
        };

        $paymentTrend = [];
        $trendGroup = $orders
            ->groupBy(fn($order) => $order->created_at->format('Y-m'))
            ->sortKeys();
        foreach ($trendGroup as $month => $grp) {
            $paymentTrend[$month] = (float) $grp->sum('final_amount');
        }

        $cashTotal = 0.0;
        $onlineTotal = 0.0;
        foreach ($orders as $order) {
            $pStatus = (int) $order->payment_status;
            if (!in_array($pStatus, [\App\Models\Order::PAYMENT_STATUS_PAID, \App\Models\Order::PAYMENT_STATUS_PARTIAL], true)) {
                continue;
            }
            $cashAmt = (float) $order->paid_cash_amount;
            $onlineAmt = (float) $order->paid_online_amount;
            if ($cashAmt <= 0 && $onlineAmt <= 0 && $pStatus === \App\Models\Order::PAYMENT_STATUS_PAID) {
                if ($normalizePaymentMethod($order->payment_method) === 'online') {
                    $onlineAmt = (float) $order->final_amount;
                } else {
                    $cashAmt = (float) $order->final_amount;
                }
            }
            $cashTotal += $cashAmt;
            $onlineTotal += $onlineAmt;
        }
        $paymentMethodData = [];
        if ($cashTotal > 0) {
            $paymentMethodData['Cash'] = $cashTotal;
        }
        if ($onlineTotal > 0) {
            $paymentMethodData['Online'] = $onlineTotal;
        }

        // ── By Source (donut) ─────────────────────────────
        $sourceData = [];
        foreach ($orders->groupBy(fn($order) => $order->source ?? 'POS') as $src => $grp) {
            $sourceData[strtoupper($src)] = (float) $grp->sum('final_amount');
        }

        $availableSources = ['POS', 'ONLINE'];
        $availablePaymentMethods = ['cash', 'online', 'cod'];

        $orders = $orders->merge($refundedOrders)->sortByDesc('created_at')->values();

        return view('reports.payments', compact(
            'orders',
            'locations',
            'totalAmount',
            'totalCount',
            'avgAmount',
            'pendingAmount',
            'pendingCount',
            'refundAmount',
            'refundCount',
            'paymentTrend',
            'paymentMethodData',
            'sourceData',
            'availableSources',
            'availablePaymentMethods',
            'startDate',
            'endDate',
            'source',
            'paymentMethod',
            'paymentStatus',
            'locationId',
            'isSuperAdmin'
        ));
    }

    public function paymentsData(Request $request)
    {
        $this->authorize('view payment reports');

        $startDate     = $request->query('start_date');
        $endDate       = $request->query('end_date');
        $locationId    = $request->query('location_id');
        $source        = $request->query('source');
        $paymentMethod = $request->query('payment_method');
        $paymentStatus = $request->query('payment_status');
        $searchValue   = $request->input('search.value');

        $user = auth()->user();
        $isSuperAdmin = $user->hasRole('super-admin');

        $applyCommonFilters = function ($q) use ($user, $isSuperAdmin, $locationId, $startDate, $endDate, $source, $paymentMethod) {
            if ($user->location_id && !$isSuperAdmin) {
                $q->where('orders.location_id', $user->location_id);
            } elseif ($locationId) {
                $q->where('orders.location_id', $locationId);
            }

            if ($startDate) {
                $q->whereDate('orders.created_at', '>=', $startDate);
            }
            if ($endDate) {
                $q->whereDate('orders.created_at', '<=', $endDate);
            }
            if ($source) {
                $q->where('orders.source', $source);
            }
            if ($paymentMethod) {
                if ($paymentMethod === 'online') {
                    $q->whereIn('orders.payment_method', ['online', 'razorpay']);
                } else {
                    $q->where('orders.payment_method', $paymentMethod);
                }
            }

            return $q;
        };

        $query = Order::with(['customer', 'payment', 'cancellationRequest'])
            ->where('orders.order_type', 'sale')
            ->whereIn('orders.status', [
                Order::STATUS_APPROVE,
                Order::STATUS_SHIPPED,
                Order::STATUS_OUT_FOR_DELIVERY,
                Order::STATUS_DELIVERED,
            ]);
        $applyCommonFilters($query);

        if ($paymentStatus) {
            $query->where('orders.payment_status', $paymentStatus);
        }

        if ($searchValue) {
            $query->where(function ($sub) use ($searchValue) {
                $sub->where('orders.order_no', 'like', "%{$searchValue}%")
                    ->orWhereHas('customer', function ($cq) use ($searchValue) {
                        $cq->where('name', 'like', "%{$searchValue}%");
                    });
            });
        }

        $refundQuery = Order::with(['customer', 'payment', 'cancellationRequest'])
            ->where('orders.order_type', 'sale')
            ->where('orders.status', Order::STATUS_CANCELLED)
            ->whereHas('cancellationRequest', function ($q) {
                $q->where('status', \App\Models\OrderCancellationRequest::STATUS_APPROVED)
                  ->where('refund_amount', '>', 0);
            });
        $applyCommonFilters($refundQuery);

        if ($searchValue) {
            $refundQuery->where(function ($sub) use ($searchValue) {
                $sub->where('orders.order_no', 'like', "%{$searchValue}%")
                    ->orWhereHas('customer', function ($cq) use ($searchValue) {
                        $cq->where('name', 'like', "%{$searchValue}%");
                    });
            });
        }

        $orderColumnMap = [
            1 => 'order_no',
            2 => 'customer',
            3 => 'source',
            4 => 'payment_method',
            5 => 'payment_status',
            6 => 'final_amount',
            7 => 'refund_amount',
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
                  ->orderByRaw("COALESCE(cust.name, 'Walk-in Customer') {$sortDir}");
            $refundQuery->leftJoin('customers as cust', 'orders.customer_id', '=', 'cust.id')
                        ->select('orders.*')
                        ->orderByRaw("COALESCE(cust.name, 'Walk-in Customer') {$sortDir}");
        } elseif ($sortKey === 'order_no') {
            $query->orderByRaw("LENGTH(orders.order_no) {$sortDir}")->orderBy("orders.order_no", $sortDir);
            $refundQuery->orderByRaw("LENGTH(orders.order_no) {$sortDir}")->orderBy("orders.order_no", $sortDir);
        } elseif ($sortKey === 'refund_amount') {
            $query->orderBy('orders.created_at', 'desc');
            $refundQuery->orderBy('orders.created_at', 'desc');
        } elseif (in_array($sortKey, ['source', 'payment_method', 'payment_status', 'final_amount', 'created_at'])) {
            $query->orderBy("orders.{$sortKey}", $sortDir);
            $refundQuery->orderBy("orders.{$sortKey}", $sortDir);
        } else {
            $query->orderBy("orders.created_at", $sortDir);
            $refundQuery->orderBy("orders.created_at", $sortDir);
        }

        $orders = $query->get();
        $refundedOrders = $refundQuery->get();

        $allOrders = $orders->merge($refundedOrders);

        $getRefundAmount = function ($order) {
            $c = $order->cancellationRequest;
            return ($c && $c->status === \App\Models\OrderCancellationRequest::STATUS_APPROVED) ? (float) $c->refund_amount : 0.0;
        };

        if ($sortKey === 'customer') {
            $allOrders = $sortDir === 'asc'
                ? $allOrders->sortBy(fn($o) => strtolower($o->customer?->name ?? 'Walk-in Customer'))->values()
                : $allOrders->sortByDesc(fn($o) => strtolower($o->customer?->name ?? 'Walk-in Customer'))->values();
        } elseif ($sortKey === 'order_no') {
            $allOrders = $sortDir === 'asc'
                ? $allOrders->sortBy(fn($o) => sprintf('%10d_%s', strlen($o->order_no), $o->order_no))->values()
                : $allOrders->sortByDesc(fn($o) => sprintf('%10d_%s', strlen($o->order_no), $o->order_no))->values();
        } elseif ($sortKey === 'final_amount') {
            $allOrders = $sortDir === 'asc'
                ? $allOrders->sort(function ($a, $b) {
                    $fA = (float) $a->final_amount;
                    $fB = (float) $b->final_amount;
                    if ($fA === $fB) {
                        return $b->created_at <=> $a->created_at;
                    }
                    return $fA <=> $fB;
                })->values()
                : $allOrders->sort(function ($a, $b) {
                    $fA = (float) $a->final_amount;
                    $fB = (float) $b->final_amount;
                    if ($fA === $fB) {
                        return $b->created_at <=> $a->created_at;
                    }
                    return $fB <=> $fA;
                })->values();
        } elseif ($sortKey === 'refund_amount') {
            $allOrders = $sortDir === 'asc'
                ? $allOrders->sort(function ($a, $b) use ($getRefundAmount) {
                    $rA = $getRefundAmount($a);
                    $rB = $getRefundAmount($b);
                    if ($rA === $rB) {
                        return $b->created_at <=> $a->created_at;
                    }
                    return $rA <=> $rB;
                })->values()
                : $allOrders->sort(function ($a, $b) use ($getRefundAmount) {
                    $rA = $getRefundAmount($a);
                    $rB = $getRefundAmount($b);
                    if ($rA === $rB) {
                        return $b->created_at <=> $a->created_at;
                    }
                    return $rB <=> $rA;
                })->values();
        } elseif ($sortKey === 'source') {
            $allOrders = $sortDir === 'asc'
                ? $allOrders->sortBy(fn($o) => strtolower($o->source ?? 'POS'))->values()
                : $allOrders->sortByDesc(fn($o) => strtolower($o->source ?? 'POS'))->values();
        } elseif ($sortKey === 'payment_method') {
            $allOrders = $sortDir === 'asc'
                ? $allOrders->sortBy(fn($o) => strtolower($o->payment_method ?? ''))->values()
                : $allOrders->sortByDesc(fn($o) => strtolower($o->payment_method ?? ''))->values();
        } elseif ($sortKey === 'payment_status') {
            $allOrders = $sortDir === 'asc'
                ? $allOrders->sortBy(fn($o) => (int) ($o->payment_status ?? 0))->values()
                : $allOrders->sortByDesc(fn($o) => (int) ($o->payment_status ?? 0))->values();
        } else {
            $allOrders = $sortDir === 'asc'
                ? $allOrders->sortBy(fn($o) => $o->created_at)->values()
                : $allOrders->sortByDesc(fn($o) => $o->created_at)->values();
        }

        $recordsTotal = $allOrders->count();
        $recordsFiltered = $recordsTotal;

        $start = (int) $request->input('start', 0);
        $length = (int) $request->input('length', 25);
        if ($length <= 0) $length = 25;

        $pagedOrders = $allOrders->slice($start, $length);

        $data = [];
        foreach ($pagedOrders as $order) {
            $payment = $order->payment;
            $cancellation = $order->cancellationRequest;
            $isRefunded = $cancellation
                && $cancellation->status === \App\Models\OrderCancellationRequest::STATUS_APPROVED
                && (float) $cancellation->refund_amount > 0;
            $sourceVal = strtoupper($order->source ?? 'POS');
            $normalizedMethod = match ($order->payment_method) {
                'razorpay' => 'online',
                default    => $order->payment_method,
            };
            $methodLabel = match ($normalizedMethod) {
                'cod'    => 'COD',
                'online' => 'Online',
                'cash'   => 'Cash',
                default  => ucwords(str_replace('_', ' ', $normalizedMethod ?? '')),
            };
            if ($isRefunded) {
                $statusLabel = 'Refunded';
                $statusClass = 'status-refunded';
            } elseif ($order->payment_status == \App\Models\Order::PAYMENT_STATUS_PAID) {
                $statusLabel = 'Paid';
                $statusClass = 'status-paid';
            } elseif ($order->payment_status == \App\Models\Order::PAYMENT_STATUS_PARTIAL) {
                $statusLabel = 'Partially Paid';
                $statusClass = 'status-partial';
            } elseif ($payment) {
                $statusLabel = $payment->status === 'captured' ? 'Paid' : ucfirst($payment->status);
                $statusClass = $payment->status === 'captured' ? 'status-paid' : 'status-' . $payment->status;
            } else {
                $statusLabel = 'Pending';
                $statusClass = 'status-pending';
            }

            $methodHtml = '';
            if (is_null($order->payment_method)) {
                $methodHtml = '<span class="text-muted">-</span>';
            } elseif ($normalizedMethod === 'online_cash') {
                $methodHtml = '<span class="gateway-badge method-cash">Cash: ' . format_price($order->paid_cash_amount) . '</span> '
                            . '<span class="gateway-badge method-online">Online: ' . format_price($order->paid_online_amount) . '</span>';
            } else {
                $methodHtml = '<span class="gateway-badge method-' . $normalizedMethod . '">' . e($methodLabel) . '</span>';
            }

            $orderNoHtml = '<a href="' . route('admin.sales.show', $order->id) . '"><code>' . e($order->order_no) . '</code></a>';

            $data[] = [
                'id'                 => $order->id,
                'invoice_no'         => $orderNoHtml,
                'raw_invoice_no'     => $order->order_no,
                'customer'           => '<span class="fw-semibold">' . e($order->customer?->name ?? 'Walk-in') . '</span>',
                'raw_customer'       => $order->customer?->name ?? 'Walk-in Customer',
                'source'             => '<span class="gateway-badge source-' . strtolower($sourceVal) . '">' . e($sourceVal) . '</span>',
                'raw_source'         => $sourceVal,
                'payment_method'     => $methodHtml,
                'raw_payment_method' => $methodLabel,
                'status'             => '<span class="gateway-badge ' . $statusClass . '">' . e($statusLabel) . '</span>',
                'raw_status'         => $statusLabel,
                'final_amount'       => format_price($order->final_amount),
                'raw_final_amount'   => (float) $order->final_amount,
                'refund_amount'      => $isRefunded ? format_price($cancellation->refund_amount) : '-',
                'raw_refund_amount'  => $isRefunded ? (float) $cancellation->refund_amount : 0,
                'date_group'         => $order->created_at->format('d M Y'),
                'date_sort'          => $order->created_at->format('Ymd'),
            ];
        }

        $totalAmount = (float) $orders->sum('final_amount');
        $pendingOrders = $orders->where('payment_status', Order::PAYMENT_STATUS_PENDING);
        $pendingFullAmount = (float) $pendingOrders->sum('final_amount');
        $partialOrders = $orders->where('payment_status', Order::PAYMENT_STATUS_PARTIAL);
        $partialDueAmount = (float) $partialOrders->sum(function ($order) {
            $paid = (float) ($order->paid_cash_amount ?? 0) + (float) ($order->paid_online_amount ?? 0);
            return max(0, (float) $order->final_amount - $paid);
        });
        $pendingAmount = $pendingFullAmount + $partialDueAmount;

        $refundAmount = (float) $refundedOrders->sum(fn($order) => (float) ($order->cancellationRequest?->refund_amount ?? 0));

        $paymentTrend = [];
        $trendGroup = $orders->groupBy(fn($order) => $order->created_at->format('Y-m'))->sortKeys();
        foreach ($trendGroup as $month => $grp) {
            $paymentTrend[$month] = (float) $grp->sum('final_amount');
        }

        $cashTotal = 0.0;
        $onlineTotal = 0.0;
        foreach ($orders as $order) {
            $pStatus = (int) $order->payment_status;
            if (!in_array($pStatus, [Order::PAYMENT_STATUS_PAID, Order::PAYMENT_STATUS_PARTIAL], true)) {
                continue;
            }
            $cashAmt = (float) $order->paid_cash_amount;
            $onlineAmt = (float) $order->paid_online_amount;
            if ($cashAmt <= 0 && $onlineAmt <= 0 && $pStatus === Order::PAYMENT_STATUS_PAID) {
                if (match ($order->payment_method) { 'razorpay' => 'online', default => (string)$order->payment_method } === 'online') {
                    $onlineAmt = (float) $order->final_amount;
                } else {
                    $cashAmt = (float) $order->final_amount;
                }
            }
            $cashTotal += $cashAmt;
            $onlineTotal += $onlineAmt;
        }
        $paymentMethodData = [];
        if ($cashTotal > 0) $paymentMethodData['Cash'] = $cashTotal;
        if ($onlineTotal > 0) $paymentMethodData['Online'] = $onlineTotal;

        $sourceData = [];
        foreach ($orders->groupBy(fn($order) => $order->source ?? 'POS') as $src => $grp) {
            $sourceData[strtoupper($src)] = (float) $grp->sum('final_amount');
        }

        return response()->json([
            'draw'            => (int) $request->input('draw', 1),
            'recordsTotal'    => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'data'            => $data,
            'stats'           => [
                'totalAmount'   => format_price($totalAmount),
                'pendingAmount' => format_price($pendingAmount),
                'refundAmount'  => format_price($refundAmount),
            ],
            'charts'          => [
                'paymentTrend'      => $paymentTrend,
                'paymentMethodData' => $paymentMethodData,
                'sourceData'        => $sourceData,
            ],
        ]);
    }

    public function exportPaymentsExcel(Request $request)
    {
        $this->authorize('view payment reports');

        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');
        $locationId = $request->query('location_id');
        $source = $request->query('source');
        $paymentMethod = $request->query('payment_method');
        $paymentStatus = $request->query('payment_status');

        $user = auth()->user();
        $isSuperAdmin = $user->hasRole('super-admin');

        if ($user->location_id && !$isSuperAdmin) {
            $locationId = $user->location_id;
        }

        $applyCommonFilters = function ($q) use ($user, $isSuperAdmin, $locationId, $startDate, $endDate, $source, $paymentMethod) {
            if ($user->location_id && !$isSuperAdmin) {
                $q->where('location_id', $user->location_id);
            } elseif ($locationId) {
                $q->where('location_id', $locationId);
            }

            if ($startDate) {
                $q->whereDate('created_at', '>=', $startDate);
            }
            if ($endDate) {
                $q->whereDate('created_at', '<=', $endDate);
            }
            if ($source) {
                $q->where('source', $source);
            }
            if ($paymentMethod) {
                if ($paymentMethod === 'online') {
                    $q->whereIn('payment_method', ['online', 'razorpay']);
                } else {
                    $q->where('payment_method', $paymentMethod);
                }
            }

            return $q;
        };

        $query = Order::with(['customer', 'payment'])
            ->where('order_type', 'sale')
            ->whereIn('status', [
                Order::STATUS_APPROVE,
                Order::STATUS_SHIPPED,
                Order::STATUS_OUT_FOR_DELIVERY,
                Order::STATUS_DELIVERED,
            ]);
        $applyCommonFilters($query);

        if ($paymentStatus) {
            $query->where('payment_status', $paymentStatus);
        }

        $orders = $query->latest()->get();

        $totalAmount = (float) $orders->sum('final_amount');
        $totalCount = $orders->count();
        $pendingOrders = $orders->where('payment_status', Order::PAYMENT_STATUS_PENDING);
        $pendingAmount = (float) $pendingOrders->sum('final_amount');
        $pendingCount = $pendingOrders->count();

        $refundQuery = Order::with(['customer', 'payment', 'cancellationRequest'])
            ->where('order_type', 'sale')
            ->where('status', Order::STATUS_CANCELLED)
            ->whereHas('cancellationRequest', function ($q) {
                $q->where('status', \App\Models\OrderCancellationRequest::STATUS_APPROVED)
                    ->where('refund_amount', '>', 0);
            });
        $applyCommonFilters($refundQuery);

        $refundedOrders = $refundQuery->latest()->get();
        $refundAmount = (float) $refundedOrders->sum(fn($order) => (float) $order->cancellationRequest->refund_amount);
        $refundCount = $refundedOrders->count();

        $allOrders = $orders->merge($refundedOrders)->sortByDesc('created_at')->values();

        if ($allOrders->isEmpty()) {
            return redirect()->back()->with('error', 'No data found for the selected filters. Nothing to export.');
        }

        $spreadsheet = new Spreadsheet();

        $titleStyle = [
            'font' => ['bold' => true, 'size' => 13, 'color' => ['rgb' => '111827']],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical'   => Alignment::VERTICAL_CENTER,
            ],
            'fill' => [
                'fillType'   => Fill::FILL_SOLID,
                'startColor' => ['rgb' => 'F2F4F7'],
            ],
        ];

        $headerStyle = [
            'font' => ['bold' => true, 'color' => ['rgb' => '1D2939'], 'size' => 11],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EAECF0']],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ];

        $borderStyle = [
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => 'D0D5DD'],
                ],
            ],
        ];

        // Sheet 1: Payments List (Main Data Table)
        $sheet1 = $spreadsheet->getActiveSheet();
        $sheet1->setTitle('Payments List');

        $sheet1->mergeCells('A1:J1');
        $sheet1->setCellValue('A1', 'Payments List Data');
        $sheet1->getStyle('A1:J1')->applyFromArray($titleStyle);
        $sheet1->getRowDimension(1)->setRowHeight(30);

        $headers1 = ['#', 'Order / Refund No', 'Customer Name', 'Source', 'Payment Method', 'Payment Status', 'Date', 'Cash Amount', 'Online Amount', 'Total Amount'];
        $columns1 = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J'];

        foreach ($headers1 as $colIdx => $headerText) {
            $sheet1->setCellValue($columns1[$colIdx] . '2', $headerText);
        }

        $sheet1->getStyle('A2:J2')->applyFromArray($headerStyle);
        $sheet1->getRowDimension(2)->setRowHeight(26);

        $paymentStatusLabels = [1 => 'Pending', 2 => 'Paid', 3 => 'Partially Paid'];
        $rowIndex1 = 3;
        $sumCashAmount = 0;
        $sumOnlineAmount = 0;
        $sumTotalAmount = 0;

        foreach ($allOrders as $idx => $order) {
            $isRefund = $order->status === Order::STATUS_CANCELLED;
            $orderNo = $isRefund ? ($order->cancellationRequest->request_no ?? $order->order_no) : $order->order_no;
            $customerName = $order->customer->name ?? 'Walk-in';
            $sourceLabel = ucfirst($order->source ?? 'pos');

            $pmRaw = strtolower((string) ($order->payment_method ?? ''));
            $methodLabel = match ($pmRaw) {
                'online_cash' => 'Online + Cash',
                'cod'         => 'COD',
                'online', 'razorpay' => 'Online',
                'cash'        => 'Cash',
                ''            => '-',
                default       => ucwords(str_replace('_', ' + ', $pmRaw)),
            };

            $cashAmt = 0.0;
            $onlineAmt = 0.0;

            if ($isRefund) {
                $statusLabel = 'Refunded';
                $totAmt = (float) ($order->cancellationRequest->refund_amount ?? 0);
            } else {
                $statusLabel = $paymentStatusLabels[$order->payment_status] ?? 'Unknown';
                $totAmt = (float) $order->final_amount;

                if ((int) $order->payment_status === Order::PAYMENT_STATUS_PAID || (int) $order->payment_status === Order::PAYMENT_STATUS_PARTIAL) {
                    if ((float) $order->paid_cash_amount > 0 || (float) $order->paid_online_amount > 0) {
                        $cashAmt = (float) $order->paid_cash_amount;
                        $onlineAmt = (float) $order->paid_online_amount;
                    } elseif (in_array($pmRaw, ['online', 'razorpay', 'upi', 'online_cash'])) {
                        $onlineAmt = $totAmt;
                    } else {
                        $cashAmt = $totAmt;
                    }
                }
            }

            $sumCashAmount += $cashAmt;
            $sumOnlineAmount += $onlineAmt;
            $sumTotalAmount += $totAmt;

            $sheet1->setCellValue('A' . $rowIndex1, $idx + 1);
            $sheet1->setCellValue('B' . $rowIndex1, $orderNo);
            $sheet1->setCellValue('C' . $rowIndex1, $customerName);
            $sheet1->setCellValue('D' . $rowIndex1, $sourceLabel);
            $sheet1->setCellValue('E' . $rowIndex1, $methodLabel);
            $sheet1->setCellValue('F' . $rowIndex1, $statusLabel);
            $sheet1->setCellValue('G' . $rowIndex1, $order->created_at->format('d-m-Y h:i A'));
            $sheet1->setCellValue('H' . $rowIndex1, '₹' . number_format($cashAmt, 2));
            $sheet1->setCellValue('I' . $rowIndex1, '₹' . number_format($onlineAmt, 2));
            $sheet1->setCellValue('J' . $rowIndex1, '₹' . number_format($totAmt, 2));

            $sheet1->getRowDimension($rowIndex1)->setRowHeight(20);
            $rowIndex1++;
        }

        // Totals Row
        $sheet1->setCellValue('A' . $rowIndex1, 'Total');
        $sheet1->setCellValue('H' . $rowIndex1, '₹' . number_format($sumCashAmount, 2));
        $sheet1->setCellValue('I' . $rowIndex1, '₹' . number_format($sumOnlineAmount, 2));
        $sheet1->setCellValue('J' . $rowIndex1, '₹' . number_format($sumTotalAmount, 2));
        $sheet1->getStyle('A' . $rowIndex1 . ':J' . $rowIndex1)->getFont()->setBold(true);
        $sheet1->getStyle('A' . $rowIndex1 . ':J' . $rowIndex1)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('EAECF0');
        $sheet1->getRowDimension($rowIndex1)->setRowHeight(24);

        $sheet1->getStyle('A2:J' . $rowIndex1)->applyFromArray($borderStyle);
        $sheet1->getStyle('A2:A' . $rowIndex1)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet1->getStyle('G2:G' . $rowIndex1)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet1->getStyle('H2:J' . $rowIndex1)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

        foreach ($columns1 as $colLetter) {
            $sheet1->getColumnDimension($colLetter)->setAutoSize(true);
        }

        // Sheet 2: Summary
        $sheet2 = $spreadsheet->createSheet();
        $sheet2->setTitle('Payment Summary');

        $sheet2->mergeCells('A1:C1');
        $sheet2->setCellValue('A1', 'Payment Summary Data');
        $sheet2->getStyle('A1:C1')->applyFromArray($titleStyle);
        $sheet2->getRowDimension(1)->setRowHeight(30);

        $sheet2->setCellValue('A2', 'Metric');
        $sheet2->setCellValue('B2', 'Count');
        $sheet2->setCellValue('C2', 'Amount');
        $sheet2->getStyle('A2:C2')->applyFromArray($headerStyle);
        $sheet2->getRowDimension(2)->setRowHeight(26);

        $summaryData = [
            ['Total Sales Payments', $totalCount, '₹' . number_format($totalAmount, 2)],
            ['Pending Payments', $pendingCount, '₹' . number_format($pendingAmount, 2)],
            ['Refunded Payments', $refundCount, '₹' . number_format($refundAmount, 2)],
        ];

        $r = 3;
        foreach ($summaryData as $row) {
            $sheet2->setCellValue('A' . $r, $row[0]);
            $sheet2->setCellValue('B' . $r, $row[1]);
            $sheet2->setCellValue('C' . $r, $row[2]);
            $sheet2->getRowDimension($r)->setRowHeight(20);
            $r++;
        }

        $sheet2->getStyle('A2:C' . ($r - 1))->applyFromArray($borderStyle);
        $sheet2->getStyle('B2:B' . ($r - 1))->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet2->getStyle('C2:C' . ($r - 1))->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $sheet2->getColumnDimension('A')->setAutoSize(true);
        $sheet2->getColumnDimension('B')->setAutoSize(true);
        $sheet2->getColumnDimension('C')->setAutoSize(true);

        $spreadsheet->setActiveSheetIndex(0);

        ActivityLogger::log('Reports', 'export', null, null, null, 'Payment report exported to Excel');

        $writer = new Xlsx($spreadsheet);
        $filename = 'payments_report_' . date('Y_m_d_His') . '.xlsx';

        return response()->streamDownload(function () use ($writer) {
            $writer->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'max-age=0',
        ]);
    }

    public function dailyReport(Request $request)
    {
        $this->authorize('view daily reports');

        [$date, $locationId, $locations, $isSuperAdmin] = $this->resolveDailyReportFilters($request);

        return view('reports.daily-report', array_merge(
            ['locations' => $locations, 'locationId' => $locationId, 'isSuperAdmin' => $isSuperAdmin, 'date' => $date],
            $this->buildDailyReportData($date, $locationId)
        ));
    }

    public function dailyReportData(Request $request)
    {
        $this->authorize('view daily reports');

        [$date, $locationId, $locations, $isSuperAdmin] = $this->resolveDailyReportFilters($request);

        return view('reports.partials.daily-report-results', array_merge(
            ['locations' => $locations, 'locationId' => $locationId, 'isSuperAdmin' => $isSuperAdmin, 'date' => $date],
            $this->buildDailyReportData($date, $locationId)
        ))->render();
    }

    public function editDailyReportCollection(SalePayment $salePayment)
    {
        $this->authorize('view daily reports');

        $user = auth()->user();
        if ($user->location_id && !$user->hasRole('super-admin')) {
            $paymentLocId = $salePayment->location_id ?: $salePayment->order?->location_id;
            if ((int) $paymentLocId !== (int) $user->location_id) {
                abort(403, 'Unauthorized branch access.');
            }
        }

        $order = $salePayment->order;
        if (!$order) {
            abort(404, 'Related sale not found.');
        }

        $otherPayments = SalePayment::where('order_id', $order->id)
            ->where('id', '!=', $salePayment->id)
            ->get();
        $otherTotal = (float) $otherPayments->sum('amount');
        $orderGrandTotal = (float) $order->final_amount;
        $maxAllowed = max(0, round($orderGrandTotal - $otherTotal, 2));
        $currentPaidTotal = (float) ($order->paid_cash_amount + $order->paid_online_amount);
        $remainingDue = max(0, $orderGrandTotal - $currentPaidTotal);

        return view('reports.partials.daily-report-collection-edit', compact(
            'salePayment',
            'order',
            'maxAllowed',
            'remainingDue'
        ));
    }

    public function updateDailyReportCollection(Request $request, SalePayment $salePayment)
    {
        $this->authorize('view daily reports');

        $user = auth()->user();
        if ($user->location_id && !$user->hasRole('super-admin')) {
            $paymentLocId = $salePayment->location_id ?: $salePayment->order?->location_id;
            if ((int) $paymentLocId !== (int) $user->location_id) {
                return response()->json(['status' => 'error', 'message' => 'Unauthorized branch access.'], 403);
            }
        }

        $validator = Validator::make($request->all(), [
            'payment_method' => ['required', 'string', 'in:cash,online,online_cash'],
            'cash_amount'    => ['nullable', 'numeric', 'min:0'],
            'online_amount'  => ['nullable', 'numeric', 'min:0'],
            'notes'          => ['nullable', 'string', 'max:1000'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 'error',
                'message' => $validator->errors()->first(),
            ], 422);
        }

        $cash = round((float) ($request->cash_amount ?? 0), 2);
        $online = round((float) ($request->online_amount ?? 0), 2);
        if ($request->payment_method === 'cash') {
            $online = 0;
        } elseif ($request->payment_method === 'online') {
            $cash = 0;
        }
        $totalThisPayment = round($cash + $online, 2);

        if ($totalThisPayment <= 0) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Total collected amount must be greater than 0.',
            ], 422);
        }

        $order = $salePayment->order;
        if (!$order) {
            return response()->json(['status' => 'error', 'message' => 'Related sale not found.'], 404);
        }

        return DB::transaction(function () use ($salePayment, $order, $cash, $online, $totalThisPayment, $request) {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $salePayment = SalePayment::whereKey($salePayment->id)->where('order_id', $order->id)->lockForUpdate()->firstOrFail();
            $otherPayments = SalePayment::where('order_id', $order->id)->whereKeyNot($salePayment->id)->get();
            $otherCash = (float) $otherPayments->sum('cash_amount');
            $otherOnline = (float) $otherPayments->sum('online_amount');
            $otherTotal = (float) $otherPayments->sum('amount');
            $newTotalPaid = round($otherTotal + $totalThisPayment, 2);
            $orderGrandTotal = round((float) $order->final_amount, 2);

            if ($newTotalPaid > $orderGrandTotal) {
                $maxAllowed = max(0, round($orderGrandTotal - $otherTotal, 2));
                return response()->json([
                    'status'  => 'error',
                    'message' => 'Collected amount cannot exceed the order remaining balance of ' . format_price($maxAllowed) . '.',
                ], 422);
            }

            $resolvedMethod = ($cash > 0 && $online > 0) ? 'online_cash' : ($online > 0 ? 'online' : 'cash');
            $oldAmount = (float) $salePayment->amount;
            $salePayment->update([
                'location_id'    => $salePayment->location_id ?: $order->location_id,
                'cash_amount'    => $cash,
                'online_amount'  => $online,
                'amount'         => $totalThisPayment,
                'payment_method' => $resolvedMethod,
                'notes'          => $request->notes,
            ]);

            $finalCash = round($otherCash + $cash, 2);
            $finalOnline = round($otherOnline + $online, 2);
            $newStatus = ($newTotalPaid >= $orderGrandTotal)
                ? Order::PAYMENT_STATUS_PAID
                : ($newTotalPaid > 0 ? Order::PAYMENT_STATUS_PARTIAL : Order::PAYMENT_STATUS_PENDING);

            $orderPaymentMethod = ($finalCash > 0 && $finalOnline > 0) ? 'online_cash' : ($finalOnline > 0 ? 'online' : 'cash');
            if ($newStatus === Order::PAYMENT_STATUS_PENDING) {
                $orderPaymentMethod = null;
            }

            Order::withoutActivityLogging(fn() => $order->update([
                'paid_cash_amount'   => $finalCash,
                'paid_online_amount' => $finalOnline,
                'payment_status'     => $newStatus,
                'payment_method'     => $orderPaymentMethod,
            ]));

            if ($order->location_id) {
                LocationBalanceTransaction::syncLocationBalance($order->location_id, LocationBalanceTransaction::BALANCE_TYPE_CASH);
                LocationBalanceTransaction::syncLocationBalance($order->location_id, LocationBalanceTransaction::BALANCE_TYPE_BANK);
            }

            ActivityLogger::log(
                'Daily Report Collections',
                'edit',
                $salePayment,
                ['amount' => $oldAmount],
                ['amount' => $totalThisPayment, 'cash' => $cash, 'online' => $online, 'notes' => $request->notes],
                'Payment collection for Sale #' . $order->order_no . ' edited (₹' . number_format($oldAmount, 2) . ' -> ₹' . number_format($totalThisPayment, 2) . ')'
            );

            return response()->json([
                'status'  => 'success',
                'message' => 'Payment collection updated successfully.',
            ]);
        });
    }

    public function destroyDailyReportCollection(Request $request, SalePayment $salePayment)
    {
        $this->authorize('view daily reports');

        $user = auth()->user();
        if ($user->location_id && !$user->hasRole('super-admin')) {
            $paymentLocId = $salePayment->location_id ?: $salePayment->order?->location_id;
            if ((int) $paymentLocId !== (int) $user->location_id) {
                return response()->json(['status' => 'error', 'message' => 'Unauthorized branch access.'], 403);
            }
        }

        $order = $salePayment->order;
        if (!$order) {
            return response()->json(['status' => 'error', 'message' => 'Related sale not found.'], 404);
        }

        $deletedAmount = (float) $salePayment->amount;

        DB::transaction(function () use ($salePayment, $order, $deletedAmount) {
            $salePayment->delete();

            $remainingPayments = SalePayment::where('order_id', $order->id)->get();
            $remCash = round((float) $remainingPayments->sum('cash_amount'), 2);
            $remOnline = round((float) $remainingPayments->sum('online_amount'), 2);
            $remTotal = round($remCash + $remOnline, 2);
            $orderGrandTotal = round((float) $order->final_amount, 2);

            $newStatus = ($remTotal >= ($orderGrandTotal - 0.01))
                ? Order::PAYMENT_STATUS_PAID
                : ($remTotal > 0 ? Order::PAYMENT_STATUS_PARTIAL : Order::PAYMENT_STATUS_PENDING);

            $orderPaymentMethod = ($remCash > 0 && $remOnline > 0) ? 'online_cash' : ($remOnline > 0 ? 'online' : 'cash');
            if ($newStatus === Order::PAYMENT_STATUS_PENDING) {
                $orderPaymentMethod = null;
            }

            Order::withoutActivityLogging(fn() => $order->update([
                'paid_cash_amount'   => $remCash,
                'paid_online_amount' => $remOnline,
                'payment_status'     => $newStatus,
                'payment_method'     => $orderPaymentMethod,
            ]));

            if ($order->location_id) {
                LocationBalanceTransaction::syncLocationBalance($order->location_id, LocationBalanceTransaction::BALANCE_TYPE_CASH);
                LocationBalanceTransaction::syncLocationBalance($order->location_id, LocationBalanceTransaction::BALANCE_TYPE_BANK);
            }

            ActivityLogger::log(
                'Daily Report Collections',
                'delete',
                $salePayment,
                ['amount' => $deletedAmount],
                null,
                'Payment collection of ₹' . number_format($deletedAmount, 2) . ' for Sale #' . $order->order_no . ' deleted'
            );
        });

        return response()->json([
            'status'  => 'success',
            'message' => 'Payment collection deleted successfully.',
        ]);
    }

    public function exportDailyReportExcel(Request $request)
    {
        $this->authorize('view daily reports');

        [$date, $locationId, $locations, $isSuperAdmin] = $this->resolveDailyReportFilters($request);
        $data = $this->buildDailyReportData($date, $locationId);

        $spreadsheet = new Spreadsheet();

        $titleStyle = [
            'font' => ['bold' => true, 'size' => 13, 'color' => ['rgb' => '111827']],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical'   => Alignment::VERTICAL_CENTER,
            ],
            'fill' => [
                'fillType'   => Fill::FILL_SOLID,
                'startColor' => ['rgb' => 'F2F4F7'],
            ],
        ];

        $headerStyle = [
            'font' => ['bold' => true, 'color' => ['rgb' => '1D2939'], 'size' => 11],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EAECF0']],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ];

        $borderStyle = [
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => 'D0D5DD'],
                ],
            ],
        ];

        // ============================================================
        // Sheet 1: Daily Summary
        // ============================================================
        $sheet0 = $spreadsheet->getActiveSheet();
        $sheet0->setTitle('Daily Summary');

        $activeLocName = $locationId ? ($locations->firstWhere('id', $locationId)->name ?? 'Selected Branch') : 'All Branches';

        $sheet0->mergeCells('A1:D1');
        $sheet0->setCellValue('A1', "Daily Report Summary Data ({$date} - {$activeLocName})");
        $sheet0->getStyle('A1:D1')->applyFromArray($titleStyle);
        $sheet0->getRowDimension(1)->setRowHeight(30);

        $headers0 = ['#', 'Metric', 'Count / Details', 'Total Amount'];
        $cols0 = ['A', 'B', 'C', 'D'];
        foreach ($headers0 as $cIdx => $hText) {
            $sheet0->setCellValue($cols0[$cIdx] . '2', $hText);
        }
        $sheet0->getStyle('A2:D2')->applyFromArray($headerStyle);
        $sheet0->getRowDimension(2)->setRowHeight(26);

        $summaryMetrics = [
            ['Total Sales', $data['totalSalesCount'] . ' Sales', '₹' . number_format($data['totalSales'], 2)],
            ['Pending Sales', '-', '₹' . number_format($data['totalPendingSales'] ?? 0, 2)],
            ['Payment Collections', ($data['totalDuesCollectedCount'] ?? 0) . ' Collections', '₹' . number_format($data['totalDuesCollectedAmount'] ?? 0, 2)],
            ['Total Purchases', $data['totalPurchasesCount'] . ' Purchases', '₹' . number_format($data['totalPurchases'], 2)],
            ['Pending Purchases', '-', '₹' . number_format($data['totalPendingPurchases'] ?? 0, 2)],
            ['Total Expenses', $data['totalExpensesCount'] . ' Expenses', '₹' . number_format($data['totalExpenses'], 2)],
            ['Purchase Bills', $data['totalTransfersCount'] . ' Bills (' . $data['totalTransfersQty'] . ' units)', '-'],
            ['Balance Transfers', $data['totalBalanceTransfersCount'] . ' Transfers', '₹' . number_format($data['totalBalanceTransfersAmount'] ?? 0, 2)],
            ['Payments Out (Supplier Payments)', ($data['totalPurchasePaymentsCount'] + $data['totalBulkPaymentsCount']) . ' Payments', '₹' . number_format($data['totalOverallPaymentsOut'] ?? 0, 2)],
        ];

        $r0 = 3;
        foreach ($summaryMetrics as $idx => $m) {
            $sheet0->setCellValue('A' . $r0, $idx + 1);
            $sheet0->setCellValue('B' . $r0, $m[0]);
            $sheet0->setCellValue('C' . $r0, $m[1]);
            $sheet0->setCellValue('D' . $r0, $m[2]);
            $sheet0->getRowDimension($r0)->setRowHeight(20);
            $r0++;
        }

        $sheet0->getStyle("A2:D" . ($r0 - 1))->applyFromArray($borderStyle);
        $sheet0->getStyle("A2:A" . ($r0 - 1))->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet0->getStyle("C2:C" . ($r0 - 1))->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet0->getStyle("D2:D" . ($r0 - 1))->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

        if ($data['branchRows']->count() > 1) {
            $r0 += 2;
            $sheet0->mergeCells("A{$r0}:I{$r0}");
            $sheet0->setCellValue("A{$r0}", 'Branch-wise Breakdown Data');
            $sheet0->getStyle("A{$r0}:I{$r0}")->applyFromArray($titleStyle);
            $sheet0->getRowDimension($r0)->setRowHeight(30);
            $r0++;

            $bbHeaders = ['#', 'Branch', 'Sales', 'Collections', 'Purchases', 'Expenses', 'Purchase Bill', 'Balance Transfer', 'Payments Out'];
            $bbCols = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I'];
            foreach ($bbHeaders as $cIdx => $hText) {
                $sheet0->setCellValue($bbCols[$cIdx] . $r0, $hText);
            }
            $sheet0->getStyle("A{$r0}:I{$r0}")->applyFromArray($headerStyle);
            $sheet0->getRowDimension($r0)->setRowHeight(26);
            $r0++;

            $bbStart = $r0;
            $sumBBSales = 0; $sumBBDues = 0; $sumBBPurchases = 0; $sumBBExpenses = 0; $sumBBTransfers = 0; $sumBBPayOut = 0;
            foreach ($data['branchRows'] as $bIdx => $bRow) {
                $sumBBSales += (float) $bRow['sales_amount'];
                $sumBBDues += (float) ($bRow['dues_collected_amount'] ?? 0);
                $sumBBPurchases += (float) $bRow['purchase_amount'];
                $sumBBExpenses += (float) $bRow['expense_amount'];
                $sumBBTransfers += (int) $bRow['transfer_count'];
                $sumBBPayOut += (float) $bRow['payment_out_total'];

                $btText = '↑ ₹' . number_format($bRow['bt_out_amount'], 2) . ' / ↓ ₹' . number_format($bRow['bt_in_amount'], 2);

                $sheet0->setCellValue("A{$r0}", $bIdx + 1);
                $sheet0->setCellValue("B{$r0}", $bRow['location_name']);
                $sheet0->setCellValue("C{$r0}", '₹' . number_format($bRow['sales_amount'], 2));
                $sheet0->setCellValue("D{$r0}", '₹' . number_format($bRow['dues_collected_amount'] ?? 0, 2));
                $sheet0->setCellValue("E{$r0}", '₹' . number_format($bRow['purchase_amount'], 2));
                $sheet0->setCellValue("F{$r0}", '₹' . number_format($bRow['expense_amount'], 2));
                $sheet0->setCellValue("G{$r0}", $bRow['transfer_count']);
                $sheet0->setCellValue("H{$r0}", $btText);
                $sheet0->setCellValue("I{$r0}", '₹' . number_format($bRow['payment_out_total'], 2));
                $sheet0->getRowDimension($r0)->setRowHeight(20);
                $r0++;
            }

            $sheet0->setCellValue("A{$r0}", 'Total');
            $sheet0->setCellValue("C{$r0}", '₹' . number_format($sumBBSales, 2));
            $sheet0->setCellValue("D{$r0}", '₹' . number_format($sumBBDues, 2));
            $sheet0->setCellValue("E{$r0}", '₹' . number_format($sumBBPurchases, 2));
            $sheet0->setCellValue("F{$r0}", '₹' . number_format($sumBBExpenses, 2));
            $sheet0->setCellValue("G{$r0}", $sumBBTransfers);
            $sheet0->setCellValue("I{$r0}", '₹' . number_format($sumBBPayOut, 2));
            $sheet0->getStyle("A{$r0}:I{$r0}")->getFont()->setBold(true);
            $sheet0->getStyle("A{$r0}:I{$r0}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('EAECF0');
            $sheet0->getRowDimension($r0)->setRowHeight(24);

            $sheet0->getStyle("A" . ($bbStart - 1) . ":I{$r0}")->applyFromArray($borderStyle);
            $sheet0->getStyle("A{$bbStart}:A{$r0}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet0->getStyle("C{$bbStart}:F{$r0}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            $sheet0->getStyle("G{$bbStart}:G{$r0}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet0->getStyle("H{$bbStart}:H{$r0}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet0->getStyle("I{$bbStart}:I{$r0}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

            foreach ($bbCols as $colLetter) {
                $sheet0->getColumnDimension($colLetter)->setAutoSize(true);
            }
        } else {
            foreach ($cols0 as $colLetter) {
                $sheet0->getColumnDimension($colLetter)->setAutoSize(true);
            }
        }

        // ============================================================
        // Sheet 2: Sales
        // ============================================================
        $sheet1 = $spreadsheet->createSheet();
        $sheet1->setTitle('Sales');
        $sheet1->mergeCells('A1:I1');
        $sheet1->setCellValue('A1', 'Sales Data');
        $sheet1->getStyle('A1:I1')->applyFromArray($titleStyle);
        $sheet1->getRowDimension(1)->setRowHeight(30);

        $headers1 = ['#', 'Sale No', 'Customer', 'Location', 'Source', 'Amount', 'Status', 'Payment Status', 'Method'];
        $cols1 = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I'];
        foreach ($headers1 as $cIdx => $hText) {
            $sheet1->setCellValue($cols1[$cIdx] . '2', $hText);
        }
        $sheet1->getStyle('A2:I2')->applyFromArray($headerStyle);
        $sheet1->getRowDimension(2)->setRowHeight(26);

        if ($data['salesRows']->isNotEmpty()) {
            $r1 = 3;
            $sumSalesAmount = 0.0;
            foreach ($data['salesRows'] as $idx => $row) {
                $amt = (float) ($row['amount'] ?? 0);
                $sumSalesAmount += $amt;
                $sheet1->setCellValue('A' . $r1, $idx + 1);
                $sheet1->setCellValue('B' . $r1, $row['sale_no'] ?? '-');
                $sheet1->setCellValue('C' . $r1, $row['customer'] ?? '-');
                $sheet1->setCellValue('D' . $r1, $row['location'] ?? '-');
                $sheet1->setCellValue('E' . $r1, $row['source'] ?? '-');
                $sheet1->setCellValue('F' . $r1, '₹' . number_format($amt, 2));
                $sheet1->setCellValue('G' . $r1, strip_tags($row['status'] ?? '-'));
                $sheet1->setCellValue('H' . $r1, strip_tags($row['payment_status'] ?? '-'));
                $sheet1->setCellValue('I' . $r1, $row['method'] ?? '-');
                $sheet1->getRowDimension($r1)->setRowHeight(20);
                $r1++;
            }
            $sheet1->setCellValue('A' . $r1, 'Total');
            $sheet1->setCellValue('F' . $r1, '₹' . number_format($sumSalesAmount, 2));
            $sheet1->getStyle("A{$r1}:I{$r1}")->getFont()->setBold(true);
            $sheet1->getStyle("A{$r1}:I{$r1}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('EAECF0');
            $sheet1->getRowDimension($r1)->setRowHeight(24);
            $sheet1->getStyle("A2:I{$r1}")->applyFromArray($borderStyle);
            $sheet1->getStyle("A2:A{$r1}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet1->getStyle("E2:E{$r1}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet1->getStyle("F2:F{$r1}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            $sheet1->getStyle("G2:I{$r1}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        } else {
            $sheet1->setCellValue('A3', 'No sales data available for the selected date.');
            $sheet1->mergeCells('A3:I3');
            $sheet1->getStyle('A2:I3')->applyFromArray($borderStyle);
        }
        foreach ($cols1 as $colLetter) {
            $sheet1->getColumnDimension($colLetter)->setAutoSize(true);
        }

        // ============================================================
        // Sheet 3: Purchases
        // ============================================================
        $sheet2 = $spreadsheet->createSheet();
        $sheet2->setTitle('Purchases');
        $sheet2->mergeCells('A1:F1');
        $sheet2->setCellValue('A1', 'Purchases Data');
        $sheet2->getStyle('A1:F1')->applyFromArray($titleStyle);
        $sheet2->getRowDimension(1)->setRowHeight(30);

        $headers2 = ['#', 'Purchase No', 'Supplier', 'Total Amount', 'Status', 'Payment Status'];
        $cols2 = ['A', 'B', 'C', 'D', 'E', 'F'];
        foreach ($headers2 as $cIdx => $hText) {
            $sheet2->setCellValue($cols2[$cIdx] . '2', $hText);
        }
        $sheet2->getStyle('A2:F2')->applyFromArray($headerStyle);
        $sheet2->getRowDimension(2)->setRowHeight(26);

        if ($data['purchaseRows']->isNotEmpty()) {
            $r2 = 3;
            $sumPurAmount = 0.0;
            foreach ($data['purchaseRows'] as $idx => $row) {
                $amt = (float) ($row['total_amount'] ?? 0);
                $sumPurAmount += $amt;
                $sheet2->setCellValue('A' . $r2, $idx + 1);
                $sheet2->setCellValue('B' . $r2, $row['purchase_no'] ?? '-');
                $sheet2->setCellValue('C' . $r2, $row['supplier'] ?? '-');
                $sheet2->setCellValue('D' . $r2, '₹' . number_format($amt, 2));
                $sheet2->setCellValue('E' . $r2, strip_tags($row['status'] ?? '-'));
                $sheet2->setCellValue('F' . $r2, strip_tags($row['payment_status'] ?? '-'));
                $sheet2->getRowDimension($r2)->setRowHeight(20);
                $r2++;
            }
            $sheet2->setCellValue('A' . $r2, 'Total');
            $sheet2->setCellValue('D' . $r2, '₹' . number_format($sumPurAmount, 2));
            $sheet2->getStyle("A{$r2}:F{$r2}")->getFont()->setBold(true);
            $sheet2->getStyle("A{$r2}:F{$r2}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('EAECF0');
            $sheet2->getRowDimension($r2)->setRowHeight(24);
            $sheet2->getStyle("A2:F{$r2}")->applyFromArray($borderStyle);
            $sheet2->getStyle("A2:A{$r2}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet2->getStyle("D2:D{$r2}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            $sheet2->getStyle("E2:F{$r2}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        } else {
            $sheet2->setCellValue('A3', 'No purchase data available for the selected date.');
            $sheet2->mergeCells('A3:F3');
            $sheet2->getStyle('A2:F3')->applyFromArray($borderStyle);
        }
        foreach ($cols2 as $colLetter) {
            $sheet2->getColumnDimension($colLetter)->setAutoSize(true);
        }

        // ============================================================
        // Sheet 4: Purchase Payments (Payments Out)
        // ============================================================
        $sheet4 = $spreadsheet->createSheet();
        $sheet4->setTitle('Purchase Payments');
        $sheet4->mergeCells('A1:G1');
        $sheet4->setCellValue('A1', 'Purchase Payments Data');
        $sheet4->getStyle('A1:G1')->applyFromArray($titleStyle);
        $sheet4->getRowDimension(1)->setRowHeight(30);

        $headers4 = ['#', 'Supplier', 'Branch', 'Method', 'Amount Paid', 'Description', 'Date & Time'];
        $cols4 = ['A', 'B', 'C', 'D', 'E', 'F', 'G'];
        foreach ($headers4 as $cIdx => $hText) {
            $sheet4->setCellValue($cols4[$cIdx] . '2', $hText);
        }
        $sheet4->getStyle('A2:G2')->applyFromArray($headerStyle);
        $sheet4->getRowDimension(2)->setRowHeight(26);

        if ($data['purchasePaymentRows']->isNotEmpty()) {
            $r4 = 3;
            $sumPayOutAmount = 0.0;
            foreach ($data['purchasePaymentRows'] as $idx => $row) {
                $amt = (float) ($row['amount'] ?? 0);
                $sumPayOutAmount += $amt;
                $sheet4->setCellValue('A' . $r4, $idx + 1);
                $sheet4->setCellValue('B' . $r4, $row['supplier'] ?? '-');
                $sheet4->setCellValue('C' . $r4, $row['location'] ?? '-');
                $sheet4->setCellValue('D' . $r4, $row['method'] ?? '-');
                $sheet4->setCellValue('E' . $r4, '₹' . number_format($amt, 2));
                $sheet4->setCellValue('F' . $r4, $row['description'] ?? '-');
                $sheet4->setCellValue('G' . $r4, $row['created_at'] ?? '-');
                $sheet4->getRowDimension($r4)->setRowHeight(20);
                $r4++;
            }
            $sheet4->setCellValue('A' . $r4, 'Total');
            $sheet4->setCellValue('E' . $r4, '₹' . number_format($sumPayOutAmount, 2));
            $sheet4->getStyle("A{$r4}:G{$r4}")->getFont()->setBold(true);
            $sheet4->getStyle("A{$r4}:G{$r4}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('EAECF0');
            $sheet4->getRowDimension($r4)->setRowHeight(24);
            $sheet4->getStyle("A2:G{$r4}")->applyFromArray($borderStyle);
            $sheet4->getStyle("A2:A{$r4}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet4->getStyle("D2:D{$r4}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet4->getStyle("E2:E{$r4}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            $sheet4->getStyle("G2:G{$r4}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        } else {
            $sheet4->setCellValue('A3', 'No purchase payment data available for the selected date.');
            $sheet4->mergeCells('A3:G3');
            $sheet4->getStyle('A2:G3')->applyFromArray($borderStyle);
        }
        foreach ($cols4 as $colLetter) {
            $sheet4->getColumnDimension($colLetter)->setAutoSize(true);
        }

        // ============================================================
        // Sheet 5: Balance Transfers
        // ============================================================
        $sheet5 = $spreadsheet->createSheet();
        $sheet5->setTitle('Balance Transfers');
        $sheet5->mergeCells('A1:I1');
        $sheet5->setCellValue('A1', 'Branch Balance Transfers Data');
        $sheet5->getStyle('A1:I1')->applyFromArray($titleStyle);
        $sheet5->getRowDimension(1)->setRowHeight(30);

        $headers5 = ['#', 'Transfer No', 'From Branch', 'To Branch', 'Type', 'Amount', 'Status', 'Notes', 'Created By'];
        $cols5 = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I'];
        foreach ($headers5 as $cIdx => $hText) {
            $sheet5->setCellValue($cols5[$cIdx] . '2', $hText);
        }
        $sheet5->getStyle('A2:I2')->applyFromArray($headerStyle);
        $sheet5->getRowDimension(2)->setRowHeight(26);

        if ($data['branchBalanceTransferRows']->isNotEmpty()) {
            $r5 = 3;
            $sumBTAmount = 0.0;
            foreach ($data['branchBalanceTransferRows'] as $idx => $row) {
                $amt = (float) ($row['amount'] ?? 0);
                $sumBTAmount += $amt;
                $sheet5->setCellValue('A' . $r5, $idx + 1);
                $sheet5->setCellValue('B' . $r5, $row['transfer_no'] ?? '-');
                $sheet5->setCellValue('C' . $r5, $row['from_location'] ?? '-');
                $sheet5->setCellValue('D' . $r5, $row['to_location'] ?? '-');
                $sheet5->setCellValue('E' . $r5, $row['balance_type'] ?? '-');
                $sheet5->setCellValue('F' . $r5, '₹' . number_format($amt, 2));
                $sheet5->setCellValue('G' . $r5, strip_tags($row['status_text'] ?? '-'));
                $sheet5->setCellValue('H' . $r5, $row['notes'] ?? '-');
                $sheet5->setCellValue('I' . $r5, $row['created_by'] ?? '-');
                $sheet5->getRowDimension($r5)->setRowHeight(20);
                $r5++;
            }
            $sheet5->setCellValue('A' . $r5, 'Total');
            $sheet5->setCellValue('F' . $r5, '₹' . number_format($sumBTAmount, 2));
            $sheet5->getStyle("A{$r5}:I{$r5}")->getFont()->setBold(true);
            $sheet5->getStyle("A{$r5}:I{$r5}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('EAECF0');
            $sheet5->getRowDimension($r5)->setRowHeight(24);
            $sheet5->getStyle("A2:I{$r5}")->applyFromArray($borderStyle);
            $sheet5->getStyle("A2:A{$r5}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet5->getStyle("E2:E{$r5}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet5->getStyle("F2:F{$r5}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            $sheet5->getStyle("G2:G{$r5}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        } else {
            $sheet5->setCellValue('A3', 'No branch balance transfer data available for the selected date.');
            $sheet5->mergeCells('A3:I3');
            $sheet5->getStyle('A2:I3')->applyFromArray($borderStyle);
        }
        foreach ($cols5 as $colLetter) {
            $sheet5->getColumnDimension($colLetter)->setAutoSize(true);
        }

        // ============================================================
        // Sheet 6: Expenses
        // ============================================================
        $sheet6 = $spreadsheet->createSheet();
        $sheet6->setTitle('Expenses');
        $sheet6->mergeCells('A1:H1');
        $sheet6->setCellValue('A1', 'Expenses Data');
        $sheet6->getStyle('A1:H1')->applyFromArray($titleStyle);
        $sheet6->getRowDimension(1)->setRowHeight(30);

        $headers6 = ['#', 'Title', 'Category', 'Amount', 'Payment Method', 'Location', 'Expense Date', 'Created By'];
        $cols6 = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H'];
        foreach ($headers6 as $cIdx => $hText) {
            $sheet6->setCellValue($cols6[$cIdx] . '2', $hText);
        }
        $sheet6->getStyle('A2:H2')->applyFromArray($headerStyle);
        $sheet6->getRowDimension(2)->setRowHeight(26);

        if ($data['expenseRows']->isNotEmpty()) {
            $r6 = 3;
            $sumExpAmount = 0.0;
            foreach ($data['expenseRows'] as $idx => $row) {
                $amt = (float) ($row['amount'] ?? 0);
                $sumExpAmount += $amt;
                $sheet6->setCellValue('A' . $r6, $idx + 1);
                $sheet6->setCellValue('B' . $r6, $row['title'] ?? '-');
                $sheet6->setCellValue('C' . $r6, $row['category'] ?? '-');
                $sheet6->setCellValue('D' . $r6, '₹' . number_format($amt, 2));
                $sheet6->setCellValue('E' . $r6, $row['payment_method'] ?? '-');
                $sheet6->setCellValue('F' . $r6, $row['location'] ?? '-');
                $sheet6->setCellValue('G' . $r6, $row['expense_date'] ?? '-');
                $sheet6->setCellValue('H' . $r6, $row['created_by'] ?? '-');
                $sheet6->getRowDimension($r6)->setRowHeight(20);
                $r6++;
            }
            $sheet6->setCellValue('A' . $r6, 'Total');
            $sheet6->setCellValue('D' . $r6, '₹' . number_format($sumExpAmount, 2));
            $sheet6->getStyle("A{$r6}:H{$r6}")->getFont()->setBold(true);
            $sheet6->getStyle("A{$r6}:H{$r6}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('EAECF0');
            $sheet6->getRowDimension($r6)->setRowHeight(24);
            $sheet6->getStyle("A2:H{$r6}")->applyFromArray($borderStyle);
            $sheet6->getStyle("A2:A{$r6}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet6->getStyle("D2:D{$r6}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            $sheet6->getStyle("G2:G{$r6}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        } else {
            $sheet6->setCellValue('A3', 'No expense data available for the selected date.');
            $sheet6->mergeCells('A3:H3');
            $sheet6->getStyle('A2:H3')->applyFromArray($borderStyle);
        }
        foreach ($cols6 as $colLetter) {
            $sheet6->getColumnDimension($colLetter)->setAutoSize(true);
        }

        // ============================================================
        // Sheet 7: Purchase Bill
        // ============================================================
        $sheet7 = $spreadsheet->createSheet();
        $sheet7->setTitle('Purchase Bill');
        $sheet7->mergeCells('A1:H1');
        $sheet7->setCellValue('A1', 'Purchase Bill Data');
        $sheet7->getStyle('A1:H1')->applyFromArray($titleStyle);
        $sheet7->getRowDimension(1)->setRowHeight(30);

        $headers7 = ['#', 'Bill No', 'Source', 'Destination', 'Total Quantity', 'Amount', 'Status', 'Created By'];
        $cols7 = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H'];
        foreach ($headers7 as $cIdx => $hText) {
            $sheet7->setCellValue($cols7[$cIdx] . '2', $hText);
        }
        $sheet7->getStyle('A2:H2')->applyFromArray($headerStyle);
        $sheet7->getRowDimension(2)->setRowHeight(26);

        if ($data['purchaseBillRows']->isNotEmpty()) {
            $r7 = 3;
            $sumBillQty = 0; $sumBillAmount = 0.0;
            foreach ($data['purchaseBillRows'] as $idx => $row) {
                $qty = (int) ($row['total_quantity'] ?? 0);
                $amt = (float) ($row['amount'] ?? 0);
                $sumBillQty += $qty;
                $sumBillAmount += $amt;
                $sheet7->setCellValue('A' . $r7, $idx + 1);
                $sheet7->setCellValue('B' . $r7, $row['bill_no'] ?? '-');
                $sheet7->setCellValue('C' . $r7, $row['source'] ?? '-');
                $sheet7->setCellValue('D' . $r7, $row['destination'] ?? '-');
                $sheet7->setCellValue('E' . $r7, $qty);
                $sheet7->setCellValue('F' . $r7, '₹' . number_format($amt, 2));
                $sheet7->setCellValue('G' . $r7, strip_tags($row['status'] ?? '-'));
                $sheet7->setCellValue('H' . $r7, $row['created_by'] ?? '-');
                $sheet7->getRowDimension($r7)->setRowHeight(20);
                $r7++;
            }
            $sheet7->setCellValue('A' . $r7, 'Total');
            $sheet7->setCellValue('E' . $r7, $sumBillQty);
            $sheet7->setCellValue('F' . $r7, '₹' . number_format($sumBillAmount, 2));
            $sheet7->getStyle("A{$r7}:H{$r7}")->getFont()->setBold(true);
            $sheet7->getStyle("A{$r7}:H{$r7}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('EAECF0');
            $sheet7->getRowDimension($r7)->setRowHeight(24);
            $sheet7->getStyle("A2:H{$r7}")->applyFromArray($borderStyle);
            $sheet7->getStyle("A2:A{$r7}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet7->getStyle("E2:F{$r7}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            $sheet7->getStyle("G2:G{$r7}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        } else {
            $sheet7->setCellValue('A3', 'No purchase bill data available for the selected date.');
            $sheet7->mergeCells('A3:H3');
            $sheet7->getStyle('A2:H3')->applyFromArray($borderStyle);
        }
        foreach ($cols7 as $colLetter) {
            $sheet7->getColumnDimension($colLetter)->setAutoSize(true);
        }

        $sheet8 = $spreadsheet->createSheet();
        $sheet8->setTitle('Payment Collections');
        $sheet8->mergeCells('A1:J1');
        $sheet8->setCellValue('A1', "Payment Collections ({$date} - {$activeLocName})");
        $sheet8->getStyle('A1:J1')->applyFromArray($titleStyle);
        $sheet8->getRowDimension(1)->setRowHeight(30);

        $headers8 = ['#', 'Date & Time', 'Sale No', 'Sale Date', 'Customer', 'Branch', 'Method', 'Amount Collected', 'Collected By', 'Notes'];
        $cols8 = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J'];
        foreach ($headers8 as $cIdx => $hText) {
            $sheet8->setCellValue($cols8[$cIdx] . '2', $hText);
        }
        $sheet8->getStyle('A2:J2')->applyFromArray($headerStyle);
        $sheet8->getRowDimension(2)->setRowHeight(26);

        if ($data['collectionRows']->isNotEmpty()) {
            $r8 = 3;
            $sumColAmount = 0.0;
            foreach ($data['collectionRows'] as $idx => $row) {
                $amt = (float) ($row['amount'] ?? 0);
                $sumColAmount += $amt;
                $sheet8->setCellValue('A' . $r8, $idx + 1);
                $sheet8->setCellValue('B' . $r8, $row['created_at'] ?? '-');
                $sheet8->setCellValue('C' . $r8, $row['sale_no'] ?? '-');
                $sheet8->setCellValue('D' . $r8, $row['sale_date'] ?? '-');
                $sheet8->setCellValue('E' . $r8, $row['customer_name'] ?? '-');
                $sheet8->setCellValue('F' . $r8, $row['location_name'] ?? '-');
                $sheet8->setCellValue('G' . $r8, $row['payment_method_label'] ?? '-');
                $sheet8->setCellValue('H' . $r8, '₹' . number_format($amt, 2));
                $sheet8->setCellValue('I' . $r8, $row['created_by'] ?? '-');
                $sheet8->setCellValue('J' . $r8, $row['notes'] ?? '-');
                $sheet8->getRowDimension($r8)->setRowHeight(20);
                $r8++;
            }
            $sheet8->setCellValue('A' . $r8, 'Total');
            $sheet8->setCellValue('H' . $r8, '₹' . number_format($sumColAmount, 2));
            $sheet8->getStyle("A{$r8}:J{$r8}")->getFont()->setBold(true);
            $sheet8->getStyle("A{$r8}:J{$r8}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('EAECF0');
            $sheet8->getRowDimension($r8)->setRowHeight(24);
            $sheet8->getStyle("A2:J{$r8}")->applyFromArray($borderStyle);
            $sheet8->getStyle("A2:A{$r8}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet8->getStyle("H2:H{$r8}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        } else {
            $sheet8->setCellValue('A3', 'No previous pending payment collections recorded on this date.');
            $sheet8->mergeCells('A3:J3');
            $sheet8->getStyle('A2:J3')->applyFromArray($borderStyle);
        }
        foreach ($cols8 as $colLetter) {
            $sheet8->getColumnDimension($colLetter)->setAutoSize(true);
        }

        $spreadsheet->setActiveSheetIndex(0);

        ActivityLogger::log('Reports', 'export', null, null, null, 'Daily report exported to Excel for ' . $date);

        $writer = new Xlsx($spreadsheet);
        $filename = 'daily_report_' . $date . '.xlsx';

        return response()->streamDownload(function () use ($writer) {
            $writer->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'max-age=0',
        ]);
    }

    private function resolveDailyReportFilters(Request $request): array
    {
        $user = auth()->user();
        $isSuperAdmin = $user->hasRole('super-admin');

        $validator = Validator::make($request->all(), [
            'date' => ['nullable', 'date_format:Y-m-d'],
            'location_id' => ['nullable', 'exists:locations,id'],
        ]);
        $date = (!$validator->fails() && $request->query('date'))
            ? $request->query('date')
            : now()->toDateString();

        if ($user->location_id && !$isSuperAdmin) {
            $locations = Location::where('id', $user->location_id)->get();
            $locationId = $user->location_id;
        } else {
            $locations = Location::where('status', 1)->orderBy('name')->get();
            $locationId = ($request->query('location_id') && !$validator->fails()) ? $request->query('location_id') : null;
        }

        return [$date, $locationId, $locations, $isSuperAdmin];
    }

    private function buildDailyReportData(string $date, $locationId): array
    {
        $user = auth()->user();
        $isSuperAdmin = $user->hasRole('super-admin');

        if ($user->location_id && !$isSuperAdmin) {
            $locations = Location::where('id', $user->location_id)->get();
        } else {
            $locations = Location::where('status', 1)->orderBy('name')->get();
        }

        $defaultLocation = Location::where('is_default', true)->first() ?? Location::first();
        $defaultLocationId = $defaultLocation ? $defaultLocation->id : null;
        $isDefaultBranchView = !$locationId || ($defaultLocationId && (int)$locationId === (int)$defaultLocationId);

        // Locations included in this report run: either the single filtered one, or every visible one
        $reportLocations = $locationId
            ? $locations->where('id', $locationId)->values()
            : $locations;
        $locationIds = $reportLocations->pluck('id');

        $orderStatuses = [Order::STATUS_APPROVE, Order::STATUS_SHIPPED, Order::STATUS_OUT_FOR_DELIVERY, Order::STATUS_DELIVERED];

        $orderStatusLabels = [1 => 'Pending', 2 => 'Approve', 3 => 'Shipped', 4 => 'Out for delivery', 5 => 'Delivered', 6 => 'Cancelled'];
        $orderStatusColors = [1 => 'bg-label-secondary', 2 => 'bg-label-success', 3 => 'bg-label-info', 4 => 'bg-label-warning', 5 => 'bg-label-success', 6 => 'bg-label-danger'];
        $orderPaymentLabels = [1 => 'Pending', 2 => 'Paid', 3 => 'Partially Paid'];
        $orderPaymentColors = [1 => 'bg-label-warning', 2 => 'bg-label-info', 3 => 'bg-label-primary'];
        $purchaseStatusLabels = [1 => 'Pending', 2 => 'Approve', 3 => 'Decline'];
        $purchaseStatusColors = [1 => 'bg-label-secondary', 2 => 'bg-label-success', 3 => 'bg-label-danger'];
        $purchasePaymentLabels = [1 => 'Pending', 2 => 'Paid', 3 => 'Partially Paid'];
        $purchasePaymentColors = [1 => 'bg-label-warning', 2 => 'bg-label-info', 3 => 'bg-label-primary'];
        $transferStatusLabels = [1 => 'Pending', 2 => 'Accepted', 3 => 'Rejected'];
        $transferStatusColors = [1 => 'bg-label-secondary', 2 => 'bg-label-success', 3 => 'bg-label-danger'];

        $badge = fn(string $label, string $color) => '<span class="badge ' . $color . '">' . $label . '</span>';

        // ── Per-location aggregates (one query each, no N+1) ──────────────

        $salesByLocation = Order::where('order_type', 'sale')
            ->whereIn('status', $orderStatuses)
            ->whereDate('created_at', $date)
            ->whereIn('location_id', $locationIds)
            ->selectRaw('location_id, COUNT(*) as cnt, SUM(final_amount) as total')
            ->groupBy('location_id')
            ->get()
            ->keyBy('location_id');

        $collectionsByLocation = SalePayment::join('orders', 'orders.id', '=', 'sale_payments.order_id')
            ->whereNull('sale_payments.deleted_at')
            ->whereNull('orders.deleted_at')
            ->whereDate('sale_payments.created_at', $date)
            ->whereIn('orders.location_id', $locationIds)
            ->selectRaw('orders.location_id as location_id, COUNT(sale_payments.id) as cnt, SUM(sale_payments.amount) as total, SUM(sale_payments.cash_amount) as total_cash, SUM(sale_payments.online_amount) as total_online')
            ->groupBy('orders.location_id')
            ->get()
            ->keyBy('location_id');

        $expensesByLocation = Expense::whereDate('expense_date', $date)
            ->whereIn('location_id', $locationIds)
            ->selectRaw('location_id, COUNT(*) as cnt, SUM(amount) as total')
            ->groupBy('location_id')
            ->get()
            ->keyBy('location_id');

        $purchasesByLocation = Purchase::query()
            ->where('status', Purchase::STATUS_APPROVE)
            ->whereDate('created_at', $date)
            ->when($locationId, function ($q) use ($locationId) {
                $q->where(function ($subQ) use ($locationId) {
                    $subQ->where('location_id', $locationId)
                         ->orWhereHas('items.allocations', fn($a) => $a->where('location_id', $locationId));
                });
            })
            ->selectRaw('COALESCE(location_id, ' . ($locationIds->first() ?? 1) . ') as location_id, COUNT(*) as cnt, SUM(total_amount) as total')
            ->groupBy('location_id')
            ->get()
            ->keyBy('location_id');

        $transfersByLocation = [];
        foreach ($locationIds as $locId) {
            $locTransfers = PurchaseBill::where('status', PurchaseBill::STATUS_ACCEPTED)
                ->whereDate('created_at', $date)
                ->where(function ($q) use ($locId) {
                    $q
                        ->where('from_location_id', $locId)
                        ->orWhere('to_location_id', $locId);
                })
                ->get();

            $cnt = $locTransfers->count();
            $billIds = $locTransfers->pluck('id');
            $qty = PurchaseBillItem::whereIn('purchase_bill_id', $billIds)->sum('quantity');

            $transfersByLocation[$locId] = ['cnt' => (int) $cnt, 'qty' => (int) $qty];
        }

        // Branch balance transfers by location (accepted)
        $btOutByLocation = BranchBalanceTransfer::whereDate('created_at', $date)
            ->whereIn('from_location_id', $locationIds)
            ->where('status', BranchBalanceTransfer::STATUS_ACCEPTED)
            ->selectRaw('from_location_id, COUNT(*) as cnt, SUM(amount) as total')
            ->groupBy('from_location_id')
            ->get()
            ->keyBy('from_location_id');

        $btInByLocation = BranchBalanceTransfer::whereDate('created_at', $date)
            ->whereIn('to_location_id', $locationIds)
            ->where('status', BranchBalanceTransfer::STATUS_ACCEPTED)
            ->selectRaw('to_location_id, COUNT(*) as cnt, SUM(amount) as total')
            ->groupBy('to_location_id')
            ->get()
            ->keyBy('to_location_id');

        // Direct purchase payments out by location
        $directPaymentsRaw = PurchasePayment::with(['purchase.supplier', 'purchase.location', 'purchase.items.allocations.location', 'createdBy'])
            ->whereNull('bulk_purchase_payment_id')
            ->whereDate('created_at', $date)
            ->get();

        $mappedDirectPayments = $directPaymentsRaw->map(function ($payment) use ($defaultLocation, $defaultLocationId) {
            $purchase = $payment->purchase;
            $allocLoc = $purchase?->items?->flatMap->allocations->first()?->location;
            $resolvedLocId = $purchase?->location_id ?: ($allocLoc?->id ?: $defaultLocationId);
            $resolvedLocName = $purchase?->location?->name ?: ($allocLoc?->name ?: ($defaultLocation->name ?? 'Head Office'));

            return [
                'type'         => 'Direct Payment',
                'purchase_no'  => $purchase?->invoice_no ?? '-',
                'supplier'     => $purchase?->supplier?->name ?? '-',
                'location'     => $resolvedLocName,
                'location_id'  => $resolvedLocId,
                'amount'       => (float) $payment->amount,
                'payment_type' => $payment->is_advance ? 'Advance Settlement' : 'Direct Payment',
                'method'       => ($purchase && $purchase->payment_method) ? ucwords(str_replace('_', ' ', (string) $purchase->payment_method)) : 'Cash',
                'description'  => $payment->is_advance ? 'Advance Settlement' : 'Direct Payment',
                'created_by'   => $payment->createdBy->name ?? '-',
                'created_at'   => $payment->created_at ? $payment->created_at->format('d M Y h:i A') : '-',
                'raw_date'     => $payment->created_at,
            ];
        });

        $bulkPaymentsRaw = BulkPurchasePayment::with(['supplier', 'createdBy'])
            ->whereDate('created_at', $date)
            ->get();

        $mappedBulkPayments = $bulkPaymentsRaw->map(function ($bulkPayment) use ($defaultLocation, $defaultLocationId) {
            return [
                'type'         => 'Bulk Payment',
                'purchase_no'  => '-',
                'supplier'     => $bulkPayment->supplier->name ?? 'All Suppliers',
                'location'     => $defaultLocation->name ?? 'Head Office',
                'location_id'  => $defaultLocationId,
                'amount'       => (float) $bulkPayment->total_amount,
                'payment_type' => 'Bulk Supplier Payment',
                'method'       => $bulkPayment->payment_method ? ucwords(str_replace('_', ' ', (string) $bulkPayment->payment_method)) : 'Cash',
                'description'  => $bulkPayment->description ?? 'Bulk Supplier Payment',
                'created_by'   => $bulkPayment->createdBy->name ?? '-',
                'created_at'   => $bulkPayment->created_at ? $bulkPayment->created_at->format('d M Y h:i A') : '-',
                'raw_date'     => $bulkPayment->created_at,
            ];
        });

        $directPaymentsByLocGroup = $mappedDirectPayments->groupBy('location_id');
        $bulkPaymentsTotalForDate = (float) $mappedBulkPayments->sum('amount');
        $bulkPaymentsCountForDate = (int) $mappedBulkPayments->count();

        $branchRows = $reportLocations->map(function ($location) use (
            $salesByLocation,
            $collectionsByLocation,
            $expensesByLocation,
            $purchasesByLocation,
            $transfersByLocation,
            $btOutByLocation,
            $btInByLocation,
            $directPaymentsByLocGroup,
            $defaultLocationId,
            $bulkPaymentsTotalForDate,
            $bulkPaymentsCountForDate
        ) {
            $sale = $salesByLocation->get($location->id);
            $col = $collectionsByLocation->get($location->id);
            $expense = $expensesByLocation->get($location->id);
            $purchase = $purchasesByLocation->get($location->id);
            $transfer = $transfersByLocation[$location->id] ?? null;
            $btOut = $btOutByLocation->get($location->id);
            $btIn = $btInByLocation->get($location->id);

            $locDirect = $directPaymentsByLocGroup->get($location->id, collect());
            $directPaymentAmount = (float) $locDirect->sum('amount');
            $directPaymentCount = (int) $locDirect->count();

            $isDefault = $defaultLocationId && (int) $location->id === (int) $defaultLocationId;
            $bulkAmount = $isDefault ? $bulkPaymentsTotalForDate : 0.0;
            $bulkCount = $isDefault ? $bulkPaymentsCountForDate : 0;

            return [
                'location_name' => $location->name,
                'is_default' => (bool) $location->is_default,
                'sales_amount' => (float) ($sale->total ?? 0),
                'sales_count' => (int) ($sale->cnt ?? 0),
                'dues_collected_amount' => (float) ($col->total ?? 0),
                'dues_collected_count' => (int) ($col->cnt ?? 0),
                'purchase_amount' => (float) ($purchase->total ?? 0),
                'purchase_count' => (int) ($purchase->cnt ?? 0),
                'expense_amount' => (float) ($expense->total ?? 0),
                'expense_count' => (int) ($expense->cnt ?? 0),
                'transfer_count' => (int) ($transfer['cnt'] ?? 0),
                'transfer_qty' => (int) ($transfer['qty'] ?? 0),
                'bt_out_amount' => (float) ($btOut->total ?? 0),
                'bt_out_count' => (int) ($btOut->cnt ?? 0),
                'bt_in_amount' => (float) ($btIn->total ?? 0),
                'bt_in_count' => (int) ($btIn->cnt ?? 0),
                'direct_payment_amount' => $directPaymentAmount,
                'direct_payment_count' => $directPaymentCount,
                'bulk_payment_amount' => $bulkAmount,
                'bulk_payment_count' => $bulkCount,
                'payment_out_total' => $directPaymentAmount + $bulkAmount,
            ];
        })->values();

        $totalSales = (float) $salesByLocation->sum('total');
        $totalSalesCount = (int) $salesByLocation->sum('cnt');

        $pendingSalesOrders = Order::where('order_type', 'sale')
            ->where('status', '!=', Order::STATUS_CANCELLED)
            ->whereDate('created_at', $date)
            ->whereIn('location_id', $locationIds)
            ->get();
        $totalPendingSales = (float) $pendingSalesOrders->sum(function ($o) {
            if ((int) $o->payment_status === Order::PAYMENT_STATUS_PAID)
                return 0;
            return max(0, (float) $o->final_amount - ((float) $o->paid_cash_amount + (float) $o->paid_online_amount));
        });

        $totalPurchases = (float) $purchasesByLocation->sum('total');
        $totalPurchasesCount = (int) $purchasesByLocation->sum('cnt');

        $approvedPurchases = Purchase::where('status', Purchase::STATUS_APPROVE)
            ->whereDate('created_at', $date)
            ->when($locationId, function ($q) use ($locationId) {
                $q->whereHas('items.allocations', function ($sub) use ($locationId) {
                    $sub->where('location_id', $locationId);
                });
            })
            ->get();
        $totalPendingPurchases = (float) $approvedPurchases->sum(fn($i) => max(0, (float) $i->total_amount - (float) $i->paid_amount));
        $totalExpenses = (float) $expensesByLocation->sum('total');
        $totalExpensesCount = (int) $expensesByLocation->sum('cnt');

        $transferOverallQuery = PurchaseBill::where('status', PurchaseBill::STATUS_ACCEPTED)
            ->whereDate('created_at', $date);

        if ($locationId) {
            $transferOverallQuery->where(function ($q) use ($locationId) {
                $q
                    ->where('from_location_id', $locationId)
                    ->orWhere('to_location_id', $locationId);
            });
        } else {
            $transferOverallQuery->where(function ($q) use ($locationIds) {
                $q
                    ->whereIn('from_location_id', $locationIds)
                    ->orWhereIn('to_location_id', $locationIds);
            });
        }

        $overallTransfers = $transferOverallQuery->get();
        $totalTransfersCount = $overallTransfers->count();
        $totalTransfersQty = PurchaseBillItem::whereIn('purchase_bill_id', $overallTransfers->pluck('id'))->sum('quantity');

        $salesRows = Order::with(['customer', 'location'])
            ->where('order_type', 'sale')
            ->whereIn('status', $orderStatuses)
            ->whereDate('created_at', $date)
            ->whereIn('location_id', $locationIds)
            ->latest()
            ->latest('id')
            ->get()
            ->values()
            ->map(function ($order, $index) use ($orderStatusLabels, $orderStatusColors, $orderPaymentLabels, $orderPaymentColors, $badge) {
                return [
                    'index' => $index + 1,
                    'sale_no' => $order->order_no,
                    'customer' => $order->customer->name ?? 'Walk-in',
                    'location' => $order->location->name ?? '-',
                    'source' => $order->source ?? 'POS',
                    'amount' => (float) $order->final_amount,
                    'status' => $badge($orderStatusLabels[$order->status] ?? '-', $orderStatusColors[$order->status] ?? 'bg-label-secondary'),
                    'payment_status' => $badge($orderPaymentLabels[$order->payment_status] ?? '-', $orderPaymentColors[$order->payment_status] ?? 'bg-label-secondary'),
                    'method' => match (strtolower((string) ($order->payment_method ?? ''))) {
                        'online_cash' => 'Online + Cash',
                        'cod'         => 'COD',
                        'upi'         => 'UPI',
                        ''            => '-',
                        default       => ucwords(str_replace('_', ' + ', (string) $order->payment_method)),
                    },
                    'payment_method' => strtolower((string) ($order->payment_method ?? '')),
                    'paid_cash_amount' => (float) ($order->paid_cash_amount ?? 0),
                    'paid_online_amount' => (float) ($order->paid_online_amount ?? 0),
                ];
            });

        $purchaseLocationMap = DB::table('purchase_items')
            ->join('purchase_allocations', 'purchase_allocations.purchase_item_id', '=', 'purchase_items.id')
            ->join('purchases', 'purchases.id', '=', 'purchase_items.purchase_id')
            ->where('purchases.status', Purchase::STATUS_APPROVE)
            ->whereDate('purchases.created_at', $date)
            ->whereIn('purchase_allocations.location_id', $locationIds)
            ->select('purchase_items.purchase_id', 'purchase_allocations.location_id')
            ->distinct()
            ->get()
            ->keyBy('purchase_id');

        $purchaseRows = Purchase::with(['supplier'])
            ->where('status', Purchase::STATUS_APPROVE)
            ->whereIn('id', $purchaseLocationMap->keys())
            ->latest()
            ->latest('id')
            ->get()
            ->values()
            ->map(function ($purchase, $index) use ($purchaseStatusLabels, $purchaseStatusColors, $purchasePaymentLabels, $purchasePaymentColors, $badge) {
                return [
                    'index' => $index + 1,
                    'purchase_no' => $purchase->invoice_no,
                    'supplier' => $purchase->supplier->name ?? '-',
                    'total_amount' => (float) $purchase->total_amount,
                    'status' => $badge($purchaseStatusLabels[$purchase->status] ?? '-', $purchaseStatusColors[$purchase->status] ?? 'bg-label-secondary'),
                    'payment_status' => $badge($purchasePaymentLabels[$purchase->payment_status] ?? '-', $purchasePaymentColors[$purchase->payment_status] ?? 'bg-label-secondary'),
                ];
            });

        $expenseRows = Expense::with(['location'])
            ->whereDate('expense_date', $date)
            ->whereIn('location_id', $locationIds)
            ->latest()
            ->latest('id')
            ->get()
            ->values()
            ->map(function ($expense, $index) {
                return [
                    'index' => $index + 1,
                    'title' => $expense->title,
                    'category' => $expense->category,
                    'amount' => (float) $expense->amount,
                    'payment_method' => $expense->payment_method,
                    'location' => $expense->location->name ?? '-',
                    'expense_date' => $expense->expense_date->format('d M Y'),
                    'created_by' => $expense->createdBy->name ?? '-',
                ];
            });

        $purchaseBillQuery = PurchaseBill::with(['fromLocation', 'toLocation', 'createdBy', 'items.product', 'items.variant'])
            ->where('status', PurchaseBill::STATUS_ACCEPTED)
            ->whereDate('created_at', $date);

        if ($locationId) {
            $purchaseBillQuery->where(function ($q) use ($locationId) {
                $q
                    ->where('from_location_id', $locationId)
                    ->orWhere('to_location_id', $locationId);
            });
        } else {
            $purchaseBillQuery->where(function ($q) use ($locationIds) {
                $q
                    ->whereIn('from_location_id', $locationIds)
                    ->orWhereIn('to_location_id', $locationIds);
            });
        }

        $purchaseBillRows = $purchaseBillQuery
            ->with(['items.product.variants', 'items.variant', 'fromLocation', 'toLocation', 'createdBy'])
            ->withCount('items')
            ->latest()
            ->latest('id')
            ->get()
            ->values()
            ->map(function ($transfer, $index) use ($transferStatusLabels, $transferStatusColors, $badge) {
                $amount = 0.0;

                foreach ($transfer->items as $item) {
                    $price = $this->resolveItemPurchasePrice($item->product, $item);
                    $amount += $price * (int) $item->quantity;
                }

                return [
                    'index' => $index + 1,
                    'bill_no' => $transfer->transfer_no,
                    'source' => $transfer->fromLocation->name ?? '-',
                    'destination' => $transfer->toLocation->name ?? '-',
                    'total_quantity' => $transfer->items->sum('quantity'),
                    'amount' => (float) $amount,
                    'status' => $badge($transferStatusLabels[$transfer->status] ?? '-', $transferStatusColors[$transfer->status] ?? 'bg-label-secondary'),
                    'created_by' => $transfer->createdBy->name ?? '-',
                ];
            });

        // ── Branch Balance Transfers ─────────────────────────────────────
        $balanceTransferStatusLabels = [
            BranchBalanceTransfer::STATUS_PENDING  => 'Pending',
            BranchBalanceTransfer::STATUS_ACCEPTED => 'Accepted',
            BranchBalanceTransfer::STATUS_REJECTED => 'Rejected',
        ];
        $balanceTransferStatusColors = [
            BranchBalanceTransfer::STATUS_PENDING  => 'bg-label-warning',
            BranchBalanceTransfer::STATUS_ACCEPTED => 'bg-label-success',
            BranchBalanceTransfer::STATUS_REJECTED => 'bg-label-danger',
        ];

        $balanceTransferQuery = BranchBalanceTransfer::with(['fromLocation', 'toLocation', 'createdBy', 'actionedBy'])
            ->whereDate('created_at', $date);

        if ($locationId) {
            $balanceTransferQuery->where(function ($q) use ($locationId) {
                $q->where('from_location_id', $locationId)
                  ->orWhere('to_location_id', $locationId);
            });
        } else {
            $balanceTransferQuery->where(function ($q) use ($locationIds) {
                $q->whereIn('from_location_id', $locationIds)
                  ->orWhereIn('to_location_id', $locationIds);
            });
        }

        $branchBalanceTransferRows = $balanceTransferQuery
            ->latest()
            ->latest('id')
            ->get()
            ->values()
            ->map(function ($transfer, $index) use ($balanceTransferStatusLabels, $balanceTransferStatusColors, $badge) {
                return [
                    'index'         => $index + 1,
                    'transfer_no'   => $transfer->transfer_no,
                    'from_location' => $transfer->fromLocation->name ?? '-',
                    'to_location'   => $transfer->toLocation->name ?? '-',
                    'balance_type'  => ucfirst($transfer->balance_type ?? 'cash'),
                    'amount'        => (float) $transfer->amount,
                    'status'        => $badge($balanceTransferStatusLabels[$transfer->status] ?? 'Pending', $balanceTransferStatusColors[$transfer->status] ?? 'bg-label-warning'),
                    'status_text'   => $balanceTransferStatusLabels[$transfer->status] ?? 'Pending',
                    'notes'         => $transfer->notes ?? '-',
                    'created_by'    => $transfer->createdBy->name ?? '-',
                    'actioned_by'   => $transfer->actionedBy->name ?? '-',
                    'created_at'    => $transfer->created_at ? $transfer->created_at->format('d M Y h:i A') : '-',
                ];
            });

        $totalBalanceTransfersCount = $branchBalanceTransferRows->count();
        $totalBalanceTransfersAmount = (float) $branchBalanceTransferRows->sum('amount');

        // ── Purchase Payments Out (Combined Direct + Bulk Payments) ──────
        if ($locationId) {
            $filteredDirect = $mappedDirectPayments->filter(fn($p) => (int)$p['location_id'] === (int)$locationId);
            $filteredBulk = ((int)$locationId === (int)$defaultLocationId) ? $mappedBulkPayments : collect();
            $combinedPayments = $filteredDirect->concat($filteredBulk);
        } else {
            $combinedPayments = $mappedDirectPayments->concat($mappedBulkPayments);
        }

        $purchasePaymentRows = $combinedPayments
            ->sortByDesc(fn($r) => $r['raw_date'] ? $r['raw_date']->timestamp : 0)
            ->values()
            ->map(function ($item, $idx) {
                $item['index'] = $idx + 1;
                return $item;
            });

        $totalPurchasePaymentsCount = (int) $mappedDirectPayments->count();
        $totalPurchasePaymentsAmount = (float) $mappedDirectPayments->sum('amount');
        $totalBulkPaymentsCount = (int) $mappedBulkPayments->count();
        $totalBulkPaymentsAmount = (float) $mappedBulkPayments->sum('amount');
        $totalOverallPaymentsOut = (float) $purchasePaymentRows->sum('amount');
        $totalOverallPaymentsOutCount = (int) $purchasePaymentRows->count();

        $collectionRows = SalePayment::with(['order.customer', 'order.location', 'createdBy', 'location'])
            ->whereDate('created_at', $date)
            ->where(function ($q) use ($locationIds) {
                $q->whereIn('location_id', $locationIds)
                  ->orWhere(function ($q2) use ($locationIds) {
                      $q2->whereNull('location_id')
                         ->whereHas('order', function ($oq) use ($locationIds) {
                             $oq->whereIn('location_id', $locationIds);
                         });
                  });
            })
            ->latest('created_at')
            ->latest('id')
            ->get()
            ->values()
            ->map(function ($payment, $index) {
                $order = $payment->order;
                $customer = $order?->customer;
                $branchName = $payment->location?->name ?: ($order?->location?->name ?: '-');
                $methodStr = $payment->payment_method === 'online_cash'
                    ? 'Cash + Online'
                    : ($payment->payment_method === 'online' ? 'Online' : 'Cash');

                $orderTotal = (float) ($order?->final_amount ?? 0);
                $paidCash = (float) ($order?->paid_cash_amount ?? 0);
                $paidOnline = (float) ($order?->paid_online_amount ?? 0);
                $totalPaid = $paidCash + $paidOnline;
                $remainingDue = max(0, $orderTotal - $totalPaid);

                return [
                    'id'                   => $payment->id,
                    'index'                => $index + 1,
                    'order_id'             => $order?->id,
                    'sale_no'              => $order?->order_no ?? '-',
                    'sale_date'            => $order?->created_at ? $order->created_at->format('d M Y') : '-',
                    'customer_name'        => $customer?->name ?? 'Walk-in',
                    'customer_phone'       => $customer?->phone ?? '-',
                    'location_name'        => $branchName,
                    'location_id'          => $order?->location_id,
                    'amount'               => (float) $payment->amount,
                    'cash_amount'          => (float) $payment->cash_amount,
                    'online_amount'        => (float) $payment->online_amount,
                    'payment_method'       => $payment->payment_method,
                    'payment_method_label' => $methodStr,
                    'notes'                => $payment->notes ?? '-',
                    'created_by'           => $payment->createdBy->name ?? '-',
                    'created_at'           => $payment->created_at ? $payment->created_at->format('d M Y, h:i A') : '-',
                    'order_total'          => $orderTotal,
                    'order_paid'           => $totalPaid,
                    'order_balance_due'    => $remainingDue,
                ];
            });

        $totalDuesCollectedAmount = (float) $collectionsByLocation->sum('total');
        $totalDuesCollectedCount  = (int) $collectionsByLocation->sum('cnt');
        $totalDuesCollectedCash   = (float) $collectionsByLocation->sum('total_cash');
        $totalDuesCollectedOnline = (float) $collectionsByLocation->sum('total_online');

        return [
            'branchRows'                   => $branchRows,
            'salesRows'                    => $salesRows,
            'collectionRows'               => $collectionRows,
            'purchaseRows'                 => $purchaseRows,
            'expenseRows'                  => $expenseRows,
            'purchaseBillRows'             => $purchaseBillRows,
            'branchBalanceTransferRows'    => $branchBalanceTransferRows,
            'purchasePaymentRows'          => $purchasePaymentRows,
            'bulkPurchasePaymentRows'      => $mappedBulkPayments,
            'isDefaultBranchView'          => $isDefaultBranchView,
            'defaultLocationName'          => $defaultLocation->name ?? 'Default Branch',
            'totalSales'                   => $totalSales,
            'totalPendingSales'            => $totalPendingSales,
            'totalSalesCount'              => $totalSalesCount,
            'totalDuesCollectedAmount'     => $totalDuesCollectedAmount,
            'totalDuesCollectedCount'      => $totalDuesCollectedCount,
            'totalDuesCollectedCash'       => $totalDuesCollectedCash,
            'totalDuesCollectedOnline'     => $totalDuesCollectedOnline,
            'totalPurchases'               => $totalPurchases,
            'totalPendingPurchases'        => $totalPendingPurchases,
            'totalPurchasesCount'          => $totalPurchasesCount,
            'totalExpenses'                => $totalExpenses,
            'totalExpensesCount'           => $totalExpensesCount,
            'totalTransfersCount'          => $totalTransfersCount,
            'totalTransfersQty'            => $totalTransfersQty,
            'totalBalanceTransfersCount'   => $totalBalanceTransfersCount,
            'totalBalanceTransfersAmount'  => $totalBalanceTransfersAmount,
            'totalPurchasePaymentsCount'   => $totalPurchasePaymentsCount,
            'totalPurchasePaymentsAmount'  => $totalPurchasePaymentsAmount,
            'totalBulkPaymentsCount'       => $totalBulkPaymentsCount,
            'totalBulkPaymentsAmount'      => $totalBulkPaymentsAmount,
            'totalOverallPaymentsOut'      => $totalOverallPaymentsOut,
            'totalOverallPaymentsOutCount' => $totalOverallPaymentsOutCount,
        ];
    }

    // ============================================================
    // CUSTOMER REPORT
    // ============================================================

    private function buildCustomerReportData(Request $request): array
    {
        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');
        $type = $request->query('type');
        $source = $request->query('source');
        $customerId = $request->query('customer_id');

        $user = auth()->user();
        $isRestricted = $user->location_id && !$user->hasRole('super-admin');

        $query = CustomerBalanceTransaction::query()
            ->whereHas('customer', function ($q) use ($isRestricted, $user) {
                $q->where('is_credit_customer', true);
                if ($isRestricted) {
                    $q->where('location_id', $user->location_id);
                }
            })
            ->with(['customer', 'createdBy']);

        if ($startDate) {
            $query->whereDate('created_at', '>=', $startDate);
        }
        if ($endDate) {
            $query->whereDate('created_at', '<=', $endDate);
        }
        if (in_array($type, [CustomerBalanceTransaction::TYPE_CREDIT, CustomerBalanceTransaction::TYPE_DEBIT], true)) {
            $query->where('type', $type);
        }
        if (in_array($source, [CustomerBalanceTransaction::SOURCE_CASH, CustomerBalanceTransaction::SOURCE_BANK], true)) {
            $query->where('source', $source);
        }
        if ($customerId) {
            $query->where('customer_id', $customerId);
        }

        $transactions = $query->orderByDesc('id')->get();

        $creditCustomers = Customer::where('is_credit_customer', true)
            ->when($isRestricted, fn($q) => $q->where('location_id', $user->location_id))
            ->orderBy('name')
            ->get();

        $obs = new \App\Observers\CustomerBalanceTransactionObserver();
        foreach ($creditCustomers as $c) {
            $obs->updateCustomerBalances($c->id);
        }

        $saleOrderNos = $transactions
            ->filter(fn($t) => $t->type === CustomerBalanceTransaction::TYPE_DEBIT)
            ->map(function ($t) {
                return preg_match('/Sale #([^\s(]+)/', $t->notes ?? '', $m) ? $m[1] : null;
            })
            ->filter()
            ->unique()
            ->values();

        $ordersByNo = Order::with('items.product', 'items.variant.attributeValue')
            ->whereIn('order_no', $saleOrderNos)
            ->get()
            ->keyBy('order_no');

        $transactions->each(function ($t) use ($ordersByNo) {
            $t->linked_order = null;
            if ($t->type === CustomerBalanceTransaction::TYPE_DEBIT && preg_match('/Sale #([^\s(]+)/', $t->notes ?? '', $m)) {
                $t->linked_order = $ordersByNo->get($m[1]);
            }
        });

        $totalCredit = (float) $transactions->where('type', CustomerBalanceTransaction::TYPE_CREDIT)->sum('amount');
        $totalDebit = (float) $transactions->where('type', CustomerBalanceTransaction::TYPE_DEBIT)->sum('amount');

        $customerIds = $transactions->pluck('customer_id')->unique();
        if ($customerId) {
            $customerIds = collect([(int) $customerId]);
        }
        $targetCustomers = Customer::whereIn('id', $customerIds)->get();
        if ($targetCustomers->isEmpty()) {
            $targetCustomers = Customer::where('is_credit_customer', true)
                ->when($isRestricted, fn($q) => $q->where('location_id', $user->location_id))
                ->get();
        }

        $cashBalance = (float) $targetCustomers->sum('cash_balance');
        $bankBalance = (float) $targetCustomers->sum('bank_balance');

        return [
            'transactions' => $transactions,
            'totalTransactions' => $transactions->count(),
            'totalCredit' => $totalCredit,
            'totalDebit' => $totalDebit,
            'cashBalance' => $cashBalance,
            'bankBalance' => $bankBalance,
            'type' => $type,
            'source' => $source,
            'startDate' => $startDate,
            'endDate' => $endDate,
            'customerId' => $customerId,
            'creditCustomers' => $creditCustomers,
            'totalWalletBalance' => $totalCredit - $totalDebit,
        ];
    }

    public function customerReport(Request $request)
    {
        $this->authorize('view customer report');

        return view('reports.customer-report', $this->buildCustomerReportData($request));
    }

    public function exportCustomerReportExcel(Request $request)
    {
        $this->authorize('view customer report');

        $data = $this->buildCustomerReportData($request);

        if ($data['transactions']->isEmpty()) {
            return redirect()->back()->with('error', 'No data found for the selected filters. Nothing to export.');
        }

        $spreadsheet = new Spreadsheet();

        $titleStyle = [
            'font' => ['bold' => true, 'size' => 13, 'color' => ['rgb' => '111827']],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical'   => Alignment::VERTICAL_CENTER,
            ],
            'fill' => [
                'fillType'   => Fill::FILL_SOLID,
                'startColor' => ['rgb' => 'F2F4F7'],
            ],
        ];

        $headerStyle = [
            'font' => ['bold' => true, 'color' => ['rgb' => '1D2939'], 'size' => 11],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EAECF0']],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ];

        $borderStyle = [
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => 'D0D5DD'],
                ],
            ],
        ];

        // Sheet 1: Transactions
        $sheet1 = $spreadsheet->getActiveSheet();
        $sheet1->setTitle('Transactions');

        $sheet1->mergeCells('A1:I1');
        $sheet1->setCellValue('A1', 'Customer Credit Transactions Data');
        $sheet1->getStyle('A1:I1')->applyFromArray($titleStyle);
        $sheet1->getRowDimension(1)->setRowHeight(30);

        $headers1 = ['#', 'Date', 'Customer Name', 'Type', 'Source', 'Amount', 'Balance After', 'Notes', 'Created By'];
        $columns1 = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I'];

        foreach ($headers1 as $colIdx => $hText) {
            $sheet1->setCellValue($columns1[$colIdx] . '2', $hText);
        }
        $sheet1->getStyle('A2:I2')->applyFromArray($headerStyle);
        $sheet1->getRowDimension(2)->setRowHeight(26);

        $rowIndex = 3;
        $totalCredit = 0;
        $totalDebit = 0;

        foreach ($data['transactions'] as $idx => $t) {
            $typeLabel = ucfirst($t->type);
            $sourceLabel = ucfirst($t->source);
            $amt = (float) $t->amount;
            $bal = (float) $t->balance_after;

            if ($t->type === CustomerBalanceTransaction::TYPE_CREDIT) {
                $totalCredit += $amt;
            } else {
                $totalDebit += $amt;
            }

            $sheet1->setCellValue('A' . $rowIndex, $idx + 1);
            $sheet1->setCellValue('B' . $rowIndex, $t->created_at->format('d-m-Y h:i A'));
            $sheet1->setCellValue('C' . $rowIndex, $t->customer->name ?? '-');
            $sheet1->setCellValue('D' . $rowIndex, $typeLabel);
            $sheet1->setCellValue('E' . $rowIndex, $sourceLabel);
            $sheet1->setCellValue('F' . $rowIndex, '₹' . number_format($amt, 2));
            $sheet1->setCellValue('G' . $rowIndex, '₹' . number_format($bal, 2));
            $sheet1->setCellValue('H' . $rowIndex, $t->notes ?? '-');
            $sheet1->setCellValue('I' . $rowIndex, $t->createdBy->name ?? '-');

            $sheet1->getRowDimension($rowIndex)->setRowHeight(20);
            $rowIndex++;
        }

        // Totals Row
        $sheet1->setCellValue('A' . $rowIndex, 'Total Credit: ₹' . number_format($totalCredit, 2) . ' | Total Debit: ₹' . number_format($totalDebit, 2));
        $sheet1->mergeCells('A' . $rowIndex . ':I' . $rowIndex);
        $sheet1->getStyle('A' . $rowIndex . ':I' . $rowIndex)->getFont()->setBold(true);
        $sheet1->getStyle('A' . $rowIndex . ':I' . $rowIndex)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('EAECF0');
        $sheet1->getRowDimension($rowIndex)->setRowHeight(24);

        $sheet1->getStyle('A2:I' . $rowIndex)->applyFromArray($borderStyle);
        $sheet1->getStyle('A2:A' . $rowIndex)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet1->getStyle('B2:B' . $rowIndex)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet1->getStyle('F2:G' . $rowIndex)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

        foreach ($columns1 as $colLetter) {
            $sheet1->getColumnDimension($colLetter)->setAutoSize(true);
        }

        // Sheet 2: Customer Balances
        if ($data['creditCustomers']->isNotEmpty()) {
            $sheet2 = $spreadsheet->createSheet();
            $sheet2->setTitle('Customer Balances');

            $sheet2->mergeCells('A1:E1');
            $sheet2->setCellValue('A1', 'Customer Credit Balances Data');
            $sheet2->getStyle('A1:E1')->applyFromArray($titleStyle);
            $sheet2->getRowDimension(1)->setRowHeight(30);

            $headers2 = ['#', 'Customer Name', 'Phone', 'Credit Limit', 'Current Credit Balance'];
            $columns2 = ['A', 'B', 'C', 'D', 'E'];

            foreach ($headers2 as $colIdx => $hText) {
                $sheet2->setCellValue($columns2[$colIdx] . '2', $hText);
            }
            $sheet2->getStyle('A2:E2')->applyFromArray($headerStyle);
            $sheet2->getRowDimension(2)->setRowHeight(26);

            $r2 = 3;
            $sumBal = 0;
            foreach ($data['creditCustomers'] as $idx => $c) {
                $bal = (float) $c->credit_balance;
                $sumBal += $bal;

                $sheet2->setCellValue('A' . $r2, $idx + 1);
                $sheet2->setCellValue('B' . $r2, $c->name);
                $sheet2->setCellValue('C' . $r2, $c->phone ?? '-');
                $sheet2->setCellValue('D' . $r2, '₹' . number_format((float) ($c->credit_limit ?? 0), 2));
                $sheet2->setCellValue('E' . $r2, '₹' . number_format($bal, 2));
                $sheet2->getRowDimension($r2)->setRowHeight(20);
                $r2++;
            }

            $sheet2->setCellValue('A' . $r2, 'Total Balance');
            $sheet2->setCellValue('E' . $r2, '₹' . number_format($sumBal, 2));
            $sheet2->getStyle('A' . $r2 . ':E' . $r2)->getFont()->setBold(true);
            $sheet2->getStyle('A2:E' . $r2)->applyFromArray($borderStyle);
            $sheet2->getStyle('D2:E' . $r2)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            foreach ($columns2 as $colLetter) {
                $sheet2->getColumnDimension($colLetter)->setAutoSize(true);
            }
        }

        $spreadsheet->setActiveSheetIndex(0);

        ActivityLogger::log('Reports', 'export', null, null, null, 'Customer credit report exported to Excel');

        $writer = new Xlsx($spreadsheet);
        $filename = 'customer_credit_report_' . date('Ymd_His') . '.xlsx';

        return response()->streamDownload(function () use ($writer) {
            $writer->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'max-age=0',
        ]);
    }

    public function customerReportDetail(Request $request)
    {
        $this->authorize('view customer report');

        $request->validate([
            'customer_id' => ['required', 'integer', 'exists:customers,id'],
        ]);

        $customer = Customer::findOrFail($request->customer_id);

        $viewer = auth()->user();
        if ($viewer->location_id && !$viewer->hasRole('super-admin') && $customer->location_id != $viewer->location_id) {
            abort(403);
        }

        $transactionType = $request->query('type');

        $transactionsQuery = $customer
            ->balanceTransactions()
            ->with('createdBy')
            ->orderByDesc('id');

        if (in_array($transactionType, [CustomerBalanceTransaction::TYPE_CREDIT, CustomerBalanceTransaction::TYPE_DEBIT], true)) {
            $transactionsQuery->where('type', $transactionType);
        }

        $transactions = $transactionsQuery->get();

        $totalCredit = $customer->balanceTransactions()->where('type', CustomerBalanceTransaction::TYPE_CREDIT)->sum('amount');
        $totalDebit = $customer->balanceTransactions()->where('type', CustomerBalanceTransaction::TYPE_DEBIT)->sum('amount');

        $saleOrderNos = $transactions
            ->filter(fn($t) => $t->type === CustomerBalanceTransaction::TYPE_DEBIT)
            ->map(function ($t) {
                return preg_match('/Sale #([^\s(]+)/', $t->notes ?? '', $m) ? $m[1] : null;
            })
            ->filter()
            ->unique()
            ->values();

        $ordersByNo = Order::with('items.product', 'items.variant.attributeValue')
            ->whereIn('order_no', $saleOrderNos)
            ->get()
            ->keyBy('order_no');

        $transactions->each(function ($t) use ($ordersByNo) {
            $t->linked_order = null;
            if ($t->type === CustomerBalanceTransaction::TYPE_DEBIT && preg_match('/Sale #([^\s(]+)/', $t->notes ?? '', $m)) {
                $t->linked_order = $ordersByNo->get($m[1]);
            }
        });

        $sales = Order::with('location')
            ->where('customer_id', $customer->id)
            ->where('order_type', 'sale')
            ->whereIn('status', [
                Order::STATUS_APPROVE,
                Order::STATUS_SHIPPED,
                Order::STATUS_OUT_FOR_DELIVERY,
                Order::STATUS_DELIVERED,
            ])
            ->orderByDesc('created_at')
            ->get();

        return view('reports.customer-report-detail', compact('customer', 'transactions', 'totalCredit', 'totalDebit', 'sales', 'transactionType'));
    }

    public function customerReportSaleProducts(Request $request)
    {
        $this->authorize('view customer report');

        $request->validate([
            'order_id' => ['required', 'integer', 'exists:orders,id'],
        ]);

        $order = Order::with([
            'items.product.variants.attributeValue.attribute',
            'items.product.primaryImage',
            'items.variant.attributeValue.attribute',
            'customer',
            'customerAddress',
            'location',
            'user',
            'coupon',
            'cancellationRequest',
        ])->findOrFail($request->order_id);

        return view('reports.partials.sale-details', compact('order'));
    }
}
