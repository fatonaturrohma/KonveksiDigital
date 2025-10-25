<?php

namespace App\Services;

use App\Models\Order;
use App\Models\RawMaterial;
use Illuminate\Support\Facades\DB;
use Exception;

class InventoryService
{
    /**
     * Memproses dan mengurangi stok bahan baku berdasarkan pesanan yang masuk.
     * Menggunakan DB Transaction untuk memastikan konsistensi data.
     *
     * @param Order $order
     * @return bool
     * @throws Exception jika stok tidak mencukupi
     */
    public function processOrderStock(Order $order): bool
    {
        // DB::transaction menjamin bahwa jika ada kegagalan (Exception/Stok Kurang)
        // di tengah proses, semua perubahan akan dibatalkan (rollback).
        return DB::transaction(function () use ($order) {

            $stockUpdates = []; // Array untuk mencatat total kebutuhan setiap bahan

            // 1. Hitung total kebutuhan bahan baku berdasarkan item pesanan
            foreach ($order->orderItems()->with('product.recipes.material')->get() as $item) {
                $orderQuantity = $item->quantity;

                // Loop melalui setiap 'resep' produk yang dipesan
                foreach ($item->product->recipes as $recipe) {
                    $material = $recipe->material;
                    $needed = $recipe->quantity_needed * $orderQuantity;

                    // Jumlahkan total kebutuhan per ID material
                    if (!isset($stockUpdates[$material->id])) {
                        $stockUpdates[$material->id] = 0;
                    }
                    $stockUpdates[$material->id] += $needed;
                }
            }

            // 2. Cek ketersediaan stok dan kurangi
            foreach ($stockUpdates as $materialId => $totalNeeded) {
                // lockForUpdate() mencegah material ini diubah oleh proses lain (concurrency)
                $material = RawMaterial::lockForUpdate()->find($materialId);

                // Jika material tidak ditemukan (error data)
                if (!$material) {
                    throw new Exception("Bahan baku dengan ID {$materialId} tidak ditemukan.");
                }

                // Cek Ketersediaan Stok (Logika Inti)
                if ($material->stock_quantity < $totalNeeded) {
                    // Stok tidak cukup! Lemparkan Exception untuk memicu DB Rollback
                    throw new Exception(
                        "Stok '{$material->name}' tidak mencukupi. Dibutuhkan {$totalNeeded} {$material->unit}, tetapi hanya tersisa {$material->stock_quantity} {$material->unit}."
                    );
                }

                // Kurangi Stok
                $material->stock_quantity -= $totalNeeded;
                $material->save();
            }

            return true; // Transaksi Sukses
        });
    }
}