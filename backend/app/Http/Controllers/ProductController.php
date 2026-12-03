<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Product;
use App\Models\ProductImage;
use App\Services\ImageService;
use Illuminate\Http\Request;

class ProductController extends Controller
{
    protected ImageService $imageService;

    public function __construct(ImageService $imageService)
    {
        $this->imageService = $imageService;
    }

    /**
     * Endpoint Publik: Daftar Produk / Katalog
     */
    public function publicIndex(Request $request)
    {
        $query = Product::with(['category', 'material', 'images'])
            ->where('is_active', true);

        // Pencarian
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('description', 'like', "%{$search}%");
            });
        }

        // Filter Kategori (mendukung category_id atau category slug/code/id)
        if ($request->filled('category_id')) {
            $query->where('category_id', $request->category_id);
        } elseif ($request->filled('category')) {
            $catVal = $request->category;
            if (is_numeric($catVal)) {
                $query->where('category_id', (int)$catVal);
            } else {
                $query->whereHas('category', function ($q) use ($catVal) {
                    $q->whereRaw('LOWER(category_code) = ?', [strtolower($catVal)])
                      ->orWhere('name', 'like', "%{$catVal}%");
                });
            }
        }

        // Sorting
        $sort = $request->get('sort', 'terbaru');
        switch ($sort) {
            case 'harga_termurah':
                $query->orderBy('unit_price', 'asc');
                break;
            case 'harga_termahal':
                $query->orderBy('unit_price', 'desc');
                break;
            case 'nama_asc':
                $query->orderBy('name', 'asc');
                break;
            case 'nama_desc':
                $query->orderBy('name', 'desc');
                break;
            case 'terbaru':
            default:
                $query->orderBy('created_at', 'desc');
                break;
        }

        $perPage = $request->get('per_page', 12);
        $products = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'status' => 'success',
            'data' => $products,
        ]);
    }

    /**
     * Endpoint Publik: Produk Berdasarkan Kategori
     */
    public function byCategory(Request $request, $categoryId)
    {
        $query = Product::with(['category', 'material', 'images'])
            ->where('is_active', true);

        if (is_numeric($categoryId)) {
            $query->where('category_id', (int)$categoryId);
        } else {
            $query->whereHas('category', function ($q) use ($categoryId) {
                $q->whereRaw('LOWER(category_code) = ?', [strtolower($categoryId)]);
            });
        }

        $products = $query->orderBy('created_at', 'desc')->paginate($request->get('per_page', 12));

        return response()->json([
            'success' => true,
            'status' => 'success',
            'data' => $products,
        ]);
    }

    /**
     * Endpoint Publik: Detail Produk
     */
    public function publicShow($id)
    {
        $product = Product::with([
            'category',
            'material.finishings',
            'material.cuttings',
            'images'
        ])
        ->where('is_active', true)
        ->findOrFail($id);

        // Produk Terkait
        $relatedProducts = Product::where('category_id', $product->category_id)
            ->where('id', '!=', $product->id)
            ->where('is_active', true)
            ->limit(4)
            ->get();

        return response()->json([
            'success' => true,
            'status' => 'success',
            'data' => [
                'product' => $product,
                'related_products' => $relatedProducts,
            ],
        ]);
    }

    /**
     * Endpoint Internal: List Semua Produk (Role 3, 2, 1)
     */
    public function index(Request $request)
    {
        $query = Product::with(['category', 'material', 'images']);

        if ($request->filled('search')) {
            $s = $request->search;
            $query->where(function ($q) use ($s) {
                $q->where('name', 'like', '%' . $s . '%')
                  ->orWhere('product_code', 'like', '%' . $s . '%');
            });
        }

        if ($request->filled('category_id')) {
            $query->where('category_id', $request->category_id);
        } elseif ($request->filled('category')) {
            $catVal = $request->category;
            if (is_numeric($catVal)) {
                $query->where('category_id', (int)$catVal);
            } else {
                $query->whereHas('category', function ($q) use ($catVal) {
                    $q->whereRaw('LOWER(category_code) = ?', [strtolower($catVal)])
                      ->orWhere('name', 'like', "%{$catVal}%");
                });
            }
        }

        if ($request->filled('is_active')) {
            $query->where('is_active', filter_var($request->is_active, FILTER_VALIDATE_BOOLEAN));
        }

        $sort = $request->get('sort', 'terbaru');
        switch ($sort) {
            case 'harga_termurah':
                $query->orderBy('unit_price', 'asc');
                break;
            case 'harga_termahal':
                $query->orderBy('unit_price', 'desc');
                break;
            case 'nama_asc':
                $query->orderBy('name', 'asc');
                break;
            case 'nama_desc':
                $query->orderBy('name', 'desc');
                break;
            default:
                $query->orderBy('created_at', 'desc');
                break;
        }

        $products = $query->paginate($request->get('per_page', 15));

        return response()->json([
            'success' => true,
            'status' => 'success',
            'data' => $products,
        ]);
    }

    /**
     * Tambah Produk Baru (Role 3, 2, 1)
     */
    public function store(Request $request)
    {
        $defaultCatId = \App\Models\ProductCategory::value('id');
        $categoryId = $request->input('category_id') ?: $defaultCatId;
        $unitPrice = $request->input('unit_price') ?? $request->input('base_price') ?? $request->input('price') ?? 0;
        $description = $request->input('description') ?: '-';
        $minOrder = $request->input('min_order') ?: 1;

        $request->merge([
            'category_id' => $categoryId,
            'unit_price' => $unitPrice,
            'description' => $description,
            'min_order' => $minOrder,
        ]);

        $request->validate([
            'name' => 'required|string|max:255',
            'category_id' => 'required|exists:product_categories,id',
            'material_id' => 'nullable|exists:materials,id',
            'description' => 'required|string',
            'min_order' => 'required|integer|min:1',
            'unit_price' => 'required|numeric|min:0',
            'cover_image' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:5120', // maks 5MB
            'gallery_images' => 'nullable|array|max:3',
            'gallery_images.*' => 'image|mimes:jpeg,png,jpg,webp|max:5120',
            'is_active' => 'boolean',
        ], [
            'gallery_images.max' => 'Galeri foto produk maksimal 3 gambar.',
            'min_order.min' => 'Minimal order harus lebih besar atau sama dengan 1.',
        ]);

        $count = Product::withTrashed()->count() + 1;
        do {
            $code = 'PRD-' . str_pad($count, 3, '0', STR_PAD_LEFT);
            $count++;
        } while (Product::withTrashed()->where('product_code', $code)->exists());

        $coverPath = null;
        $extraImages = [];
        if ($request->hasFile('cover_image')) {
            $coverPath = $this->imageService->convertToWebp($request->file('cover_image'), 'products', 2048, 88);
        }
        if ($request->hasFile('images')) {
            $uploaded = $request->file('images');
            if (!$coverPath && count($uploaded) > 0) {
                $coverPath = $this->imageService->convertToWebp($uploaded[0], 'products', 2048, 88);
                $extraImages = array_slice($uploaded, 1, 3);
            } else {
                $extraImages = array_slice($uploaded, 0, 3);
            }
        }

        $product = Product::create([
            'product_code' => $code,
            'name' => $request->name,
            'category_id' => $request->category_id,
            'material_id' => $request->material_id,
            'description' => $request->description,
            'min_order' => $request->min_order,
            'unit_price' => $request->unit_price,
            'cover_image' => $coverPath,
            'is_active' => $request->get('is_active', true),
        ]);

        // Simpan Galeri (Maksimal 3 Gambar WebP)
        $galleryFiles = $request->hasFile('gallery_images') ? $request->file('gallery_images') : $extraImages;
        if (!empty($galleryFiles)) {
            foreach (array_slice($galleryFiles, 0, 3) as $idx => $img) {
                $galleryPath = $this->imageService->convertToWebp($img, 'products', 2048, 88);
                ProductImage::create([
                    'product_id' => $product->id,
                    'image_path' => $galleryPath,
                    'sort_order' => $idx + 1,
                ]);
            }
        }

        AuditLog::log('create_product', 'products', $product->id, null, $product->toArray());

        return response()->json([
            'success' => true,
            'status' => 'success',
            'message' => 'Produk berhasil ditambahkan.',
            'data' => $product->load(['category', 'material', 'images']),
        ], 201);
    }

    /**
     * Tampilkan Detail Produk Internal
     */
    public function show($product)
    {
        $product = $product instanceof Product ? $product : Product::findOrFail($product);
        return response()->json([
            'success' => true,
            'status' => 'success',
            'data' => $product->load(['category', 'material.finishings', 'material.cuttings', 'images']),
        ]);
    }

    /**
     * Update Produk
     */
    public function update(Request $request, $product)
    {
        $product = $product instanceof Product ? $product : Product::findOrFail($product);
        $defaultCatId = $product->category_id ?: \App\Models\ProductCategory::value('id');
        $categoryId = $request->input('category_id') ?: $defaultCatId;
        $unitPrice = $request->input('unit_price') ?? $request->input('base_price') ?? $request->input('price') ?? $product->unit_price ?? 0;
        $description = $request->input('description') ?: $product->description ?: '-';
        $minOrder = $request->input('min_order') ?: $product->min_order ?: 1;

        $request->merge([
            'category_id' => $categoryId,
            'unit_price' => $unitPrice,
            'description' => $description,
            'min_order' => $minOrder,
        ]);

        $request->validate([
            'name' => 'required|string|max:255',
            'category_id' => 'required|exists:product_categories,id',
            'material_id' => 'nullable|exists:materials,id',
            'description' => 'required|string',
            'min_order' => 'required|integer|min:1',
            'unit_price' => 'required|numeric|min:0',
            'cover_image' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:5120',
            'is_active' => 'boolean',
        ]);

        $old = $product->toArray();

        $data = [
            'name' => $request->name,
            'category_id' => $request->category_id,
            'material_id' => $request->material_id,
            'description' => $request->description,
            'min_order' => $request->min_order,
            'unit_price' => $request->unit_price,
            'is_active' => $request->get('is_active', $product->is_active),
        ];

        $extraImages = [];
        if ($request->hasFile('cover_image')) {
            $this->imageService->deleteImage($product->cover_image);
            $data['cover_image'] = $this->imageService->convertToWebp($request->file('cover_image'), 'products', 2048, 88);
        } elseif ($request->hasFile('images')) {
            $uploaded = $request->file('images');
            if (count($uploaded) > 0) {
                $this->imageService->deleteImage($product->cover_image);
                $data['cover_image'] = $this->imageService->convertToWebp($uploaded[0], 'products', 2048, 88);
                $extraImages = array_slice($uploaded, 1, 3);
            }
        }

        $product->update($data);

        // Jika ada unggahan galeri tambahan
        $galleryFiles = $request->hasFile('gallery_images') ? $request->file('gallery_images') : $extraImages;
        if (!empty($galleryFiles)) {
            $currentCount = $product->images()->count();
            $availableSlots = 3 - $currentCount;

            if ($availableSlots > 0) {
                $images = array_slice($galleryFiles, 0, $availableSlots);
                foreach ($images as $idx => $img) {
                    $galleryPath = $this->imageService->convertToWebp($img, 'products', 2048, 88);
                    ProductImage::create([
                        'product_id' => $product->id,
                        'image_path' => $galleryPath,
                        'sort_order' => $currentCount + $idx + 1,
                    ]);
                }
            }
        }

        AuditLog::log('update_product', 'products', $product->id, $old, $product->toArray());

        return response()->json([
            'success' => true,
            'status' => 'success',
            'message' => 'Produk berhasil diperbarui.',
            'data' => $product->load(['category', 'material', 'images']),
        ]);
    }

    /**
     * Hapus Satu Gambar Galeri
     */
    public function deleteGalleryImage(Product $product, ProductImage $image)
    {
        if ($image->product_id !== $product->id) {
            return response()->json(['success' => false, 'status' => 'error', 'message' => 'Gambar tidak sesuai dengan produk.'], 403);
        }

        $this->imageService->deleteImage($image->image_path);
        $image->delete();

        return response()->json([
            'success' => true,
            'status' => 'success',
            'message' => 'Foto galeri berhasil dihapus.',
        ]);
    }

    /**
     * Hapus Produk (Soft Delete)
     */
    public function destroy($product)
    {
        $product = $product instanceof Product ? $product : Product::findOrFail($product);
        $product->delete();
        AuditLog::log('delete_product', 'products', $product->id);

        return response()->json([
            'success' => true,
            'status' => 'success',
            'message' => 'Produk berhasil dihapus.',
        ]);
    }
}
