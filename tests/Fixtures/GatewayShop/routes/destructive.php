<?php

declare(strict_types=1);

use Fixtures\GatewayShop\Http\Controllers\ApiShopAddressController;
use Fixtures\GatewayShop\Http\Controllers\ShopDestructiveController;
use Illuminate\Support\Facades\Route;

// Loaded only by DestructiveGatewayTestCase (this file declares its own groups), so the GatewayShop golden
// discovery and manifest files do not change.
Route::middleware(['web', 'auth'])->group(function (): void {
    Route::delete('shop/addresses', [ShopDestructiveController::class, 'destroyAddresses'])->name('shop.addresses.destroy-all');
    Route::delete('shop/addresses/many', [ShopDestructiveController::class, 'destroyManyAddresses'])->name('shop.addresses.destroy-many');
    Route::delete('shop/addresses/{address}', [ShopDestructiveController::class, 'destroyAddress'])->where('address', '[0-9]+')->name('shop.addresses.destroy');
    Route::delete('shop/user-addresses/{user_address}', [ShopDestructiveController::class, 'destroyUserAddress'])->where('user_address', '[0-9]+')->name('shop.user-addresses.destroy');
    Route::delete('shop/addresses/{address}/purge', [ShopDestructiveController::class, 'purgeAddress'])->where('address', '[0-9]+')->name('shop.addresses.purge');
    Route::delete('shop/addresses/{id}/raw', [ShopDestructiveController::class, 'destroyRawAddress'])->where('id', '[0-9]+')->name('shop.addresses.raw');
    Route::delete('shop/addresses/{address}/via-service', [ShopDestructiveController::class, 'archiveViaService'])->where('address', '[0-9]+')->name('shop.addresses.via-service');
    Route::delete('shop/addresses/{address}/sneaky', [ShopDestructiveController::class, 'destroySneakyAddress'])->where('address', '[0-9]+')->name('shop.addresses.sneaky');
    Route::post('shop/addresses/{address}/archive', [ShopDestructiveController::class, 'archiveAddress'])->where('address', '[0-9]+')->name('shop.addresses.archive');
    Route::patch('shop/addresses/{address}/restore', [ShopDestructiveController::class, 'restoreAddress'])->where('address', '[0-9]+')->name('shop.addresses.restore');
    Route::delete('shop/notes/{note}', [ShopDestructiveController::class, 'destroyNote'])->where('note', '[0-9]+')->name('shop.notes.destroy');
    Route::match(['DELETE', 'POST'], 'shop/notes/{note}/mixed', [ShopDestructiveController::class, 'destroyMixedNote'])->where('note', '[0-9]+')->name('shop.notes.mixed');
    Route::delete('shop/coupons/{coupon}', [ShopDestructiveController::class, 'destroyCoupon'])->where('coupon', '[0-9]+')->name('shop.coupons.destroy');
    Route::delete('shop/invoices/{invoice}', [ShopDestructiveController::class, 'destroyInvoice'])->where('invoice', '[0-9]+')->name('shop.invoices.destroy');
    Route::delete('shop/comments/{comment}', [ShopDestructiveController::class, 'destroyComment'])->where('comment', '[0-9]+')->name('shop.comments.destroy');
    Route::delete('shop/attachments/{attachment}', [ShopDestructiveController::class, 'destroyAttachment'])->where('attachment', '[0-9]+')->name('shop.attachments.destroy');
    Route::delete('shop/shredders/{shredder}', [ShopDestructiveController::class, 'destroyShredder'])->where('shredder', '[0-9]+')->name('shop.shredders.destroy');
    Route::delete('shop/each', [ShopDestructiveController::class, 'destroyEach'])->name('shop.each');
    Route::delete('shop/both/{address}/{note}', [ShopDestructiveController::class, 'destroyBoth'])->where(['address' => '[0-9]+', 'note' => '[0-9]+'])->name('shop.both');
    Route::delete('shop/truncate', [ShopDestructiveController::class, 'truncateAddresses'])->name('shop.truncate');
    Route::delete('shop/addresses/{id}/local', [ShopDestructiveController::class, 'destroyLocal'])->where('id', '[0-9]+')->name('shop.addresses.local');
    Route::delete('shop/addresses/{address}/reassigned', [ShopDestructiveController::class, 'destroyReassigned'])->where('address', '[0-9]+')->name('shop.addresses.reassigned');
    Route::delete('shop/addresses/{address}/untyped', [ShopDestructiveController::class, 'destroyUntyped'])->where('address', '[0-9]+')->name('shop.addresses.untyped');
    Route::delete('shop/addresses/{other}/unbound', [ShopDestructiveController::class, 'destroyUnbound'])->where('other', '[0-9]+')->name('shop.addresses.unbound');
    Route::delete('shop/addresses/{address}/quiet', [ShopDestructiveController::class, 'destroyQuietly'])->where('address', '[0-9]+')->name('shop.addresses.quiet');
    Route::delete('shop/addresses/{address}/or-fail', [ShopDestructiveController::class, 'destroyOrFail'])->where('address', '[0-9]+')->name('shop.addresses.or-fail');
    Route::delete('shop/addresses/{address}/purge-quietly', [ShopDestructiveController::class, 'purgeQuietly'])->where('address', '[0-9]+')->name('shop.addresses.purge-quietly');
});

Route::middleware(['web', 'auth:token'])->delete('api/shop/addresses/{address}', [ApiShopAddressController::class, 'destroy'])->where('address', '[0-9]+')->name('api.shop.addresses.destroy');
