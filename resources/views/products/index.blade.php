@extends('layouts.app')

@section('content')
    <style>
        .prod-mobile-cards {
            display: none;
        }
        @media (max-width: 767.98px) {
            .prod-page-header {
                flex-direction: column;
                align-items: stretch !important;
                gap: 10px;
            }
            .prod-page-header .btn {
                width: 100%;
                min-height: 42px;
                justify-content: center;
            }
            .prod-desktop-table-wrap {
                display: none !important;
            }
            .prod-mobile-cards {
                display: flex;
                flex-direction: column;
                gap: 10px;
            }
            .prod-mcard {
                background: linear-gradient(180deg, rgba(34, 22, 27, 0.92) 0%, rgba(21, 14, 18, 0.96) 100%);
                border: 1px solid rgba(229, 184, 168, 0.14);
                border-radius: 14px;
                padding: 13px 14px;
                display: flex;
                flex-direction: column;
                gap: 8px;
            }
            .prod-mcard-top {
                display: flex;
                align-items: flex-start;
                justify-content: space-between;
                gap: 8px;
            }
            .prod-mcard-name {
                font-size: 0.94rem;
                font-weight: 700;
                color: #f8efe6;
                line-height: 1.25;
                word-break: break-word;
            }
            .prod-mcard-price {
                font-size: 0.92rem;
                font-weight: 700;
                color: #e79a91;
                white-space: nowrap;
                font-variant-numeric: tabular-nums;
            }
            .prod-mcard-meta {
                display: flex;
                align-items: center;
                justify-content: space-between;
                flex-wrap: wrap;
                gap: 6px;
                font-size: 0.78rem;
                color: #b8a29a;
            }
            .prod-mcard-actions {
                display: flex;
                gap: 8px;
                padding-top: 8px;
                border-top: 1px solid rgba(255, 255, 255, 0.06);
            }
            .prod-mcard-actions .btn {
                min-height: 38px;
            }
            .prod-mcard-actions .edit-btn {
                flex: 1 1 auto;
            }
            #productModal .modal-body {
                max-height: 80vh;
                overflow-y: auto;
            }
        }
    </style>

    @include('products._subnav', ['activeTab' => 'catalog'])

    <div class="d-flex justify-content-between align-items-center mb-3 prod-page-header">
        <h4 class="mb-0">Retail Products</h4>
        @moduleEdit('products')
            <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#productModal">
                + Add Product
            </button>
        @endmoduleEdit
    </div>

    <div class="table-responsive prod-desktop-table-wrap">
    <table class="table table-bordered align-middle">
        <thead>
            <tr>
                <th>Name</th>
                <th>SKU</th>
                <th>Price (QAR)</th>
                <th>Stock</th>
                <th width="120">Actions</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($products as $product)
                <tr>
                    <td>{{ $product->name }}</td>
                    <td>{{ $product->sku ?? '—' }}</td>
                    <td>{{ number_format($product->price, 2) }}</td>
                    <td>
                        @php
                            $stockQty = (int) ($product->stock_quantity ?? 0);
                            $lowThresh = (int) ($product->low_stock_threshold ?? 3);
                        @endphp
                        @if ($stockQty <= 0)
                            <span class="badge bg-danger">{{ $stockQty }} · Out of Stock</span>
                        @elseif ($stockQty <= $lowThresh)
                            <span class="badge bg-warning text-dark">{{ $stockQty }} · Low Stock</span>
                        @else
                            <span class="badge bg-success">{{ $stockQty }} in stock</span>
                        @endif
                    </td>
                    <td class="text-nowrap">
                        @moduleEdit('products')
                            <button type="button" class="btn btn-sm btn-outline-warning edit-btn" data-product='@json($product)' title="Edit">
                                <i class="bi bi-pencil-square"></i></button>

                            <form action="{{ route('products.destroy', $product->id) }}" method="POST" class="d-inline">
                                @csrf @method('DELETE')
                                <button type="submit" class="btn btn-sm btn-outline-danger" title="Delete" onclick="return confirm('Delete this product?')">
                                    <i class="bi bi-trash"></i></button>
                            </form>
                        @else
                            <span class="text-muted small">—</span>
                        @endmoduleEdit
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="5" class="text-center">No products yet</td>
                </tr>
            @endforelse
        </tbody>
    </table>
    </div>

    {{-- Mobile-Only Retail Products Cards (< 768px — Desktop >= 768px untouched) --}}
    <div class="prod-mobile-cards" id="productsMobileCardList" aria-label="Products mobile list">
        @forelse ($products as $product)
            @php
                $mStockQty = (int) ($product->stock_quantity ?? 0);
                $mLowThresh = (int) ($product->low_stock_threshold ?? 3);
            @endphp
            <article class="prod-mcard">
                <div class="prod-mcard-top">
                    <div class="prod-mcard-name">{{ $product->name }}</div>
                    <div class="prod-mcard-price">{{ number_format($product->price, 2) }} QAR</div>
                </div>
                <div class="prod-mcard-meta">
                    <span>SKU: <strong style="color:#f2e6e2;">{{ $product->sku ?? '—' }}</strong></span>
                    @if ($mStockQty <= 0)
                        <span class="badge bg-danger">{{ $mStockQty }} · Out of Stock</span>
                    @elseif ($mStockQty <= $mLowThresh)
                        <span class="badge bg-warning text-dark">{{ $mStockQty }} · Low Stock</span>
                    @else
                        <span class="badge bg-success">{{ $mStockQty }} in stock</span>
                    @endif
                </div>
                @moduleEdit('products')
                    <div class="prod-mcard-actions">
                        <button type="button" class="btn btn-sm btn-outline-warning edit-btn" data-product='@json($product)'>
                            <i class="bi bi-pencil-square me-1"></i> Edit
                        </button>
                        <form action="{{ route('products.destroy', $product->id) }}" method="POST" class="m-0">
                            @csrf @method('DELETE')
                            <button type="submit" class="btn btn-sm btn-outline-danger" title="Delete" aria-label="Delete {{ $product->name }}" onclick="return confirm('Delete this product?')">
                                <i class="bi bi-trash"></i>
                            </button>
                        </form>
                    </div>
                @endmoduleEdit
            </article>
        @empty
            <div class="text-center text-muted py-4">No products yet</div>
        @endforelse
    </div>

    @moduleEdit('products')
        @include('products.main-form')

        <script>
            document.querySelectorAll('.edit-btn').forEach(btn => {
                btn.addEventListener('click', function() {
                    editProduct(JSON.parse(this.dataset.product));
                });
            });

            function editProduct(product) {
                const modal = new bootstrap.Modal(document.getElementById('productModal'));

                document.getElementById('modalTitle').innerText = 'Edit Product';
                document.getElementById('productForm').action = `/products/${product.id}`;
                document.getElementById('formMethod').value = 'PUT';

                document.getElementById('productName').value = product.name;
                document.getElementById('productSku').value = product.sku ?? '';
                document.getElementById('productPrice').value = product.price;
                if (document.getElementById('productStock')) {
                    document.getElementById('productStock').value = product.stock_quantity ?? 0;
                }
                if (document.getElementById('productLowStockThreshold')) {
                    document.getElementById('productLowStockThreshold').value = product.low_stock_threshold ?? 3;
                }

                modal.show();
            }

            document.getElementById('productModal').addEventListener('hidden.bs.modal', function() {
                document.getElementById('modalTitle').innerText = 'Add Product';
                document.getElementById('productForm').action = '{{ route('products.store') }}';
                document.getElementById('formMethod').value = '';
                document.getElementById('productForm').reset();
            });
        </script>
    @endmoduleEdit
@endsection
