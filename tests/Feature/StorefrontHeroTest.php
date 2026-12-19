<?php

use App\Models\ItemDetail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('keeps the selected hero when products are added or stock changes', function (): void {
    $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
    $hero = ItemDetail::factory()->create(['name' => 'Blade Fan', 'status' => true, 'quantity' => 4, 'img' => '/fan.png']);
    $this->patchJson('/api/v1/admin/inventory/'.$hero->id.'/hero')->assertOk()->assertJsonPath('hero_item_id', $hero->id);
    ItemDetail::factory()->create(['name' => 'AAA New Part', 'status' => true, 'quantity' => 10, 'img' => '/new.png']);
    $hero->update(['quantity' => 0]);
    $this->getJson('/api/v1/store/catalog')->assertOk()->assertJsonPath('hero_item_id', $hero->id);
    $this->getJson('/api/v1/admin/inventory')->assertOk()->assertJsonPath('hero_item_id', $hero->id);
});

it('only changes the selection through an administrator action', function (): void {
    $first = ItemDetail::factory()->create(['status' => true, 'img' => '/first.png']);
    $next = ItemDetail::factory()->create(['status' => true, 'img' => '/next.png']);
    DB::table('storefront_settings')->where('id', 1)->update(['hero_item_id' => $first->id]);
    $url = '/api/v1/admin/inventory/'.$next->id.'/hero';
    $this->patchJson($url)->assertUnauthorized();
    $this->actingAs(User::factory()->create(['role' => 'staff', 'is_active' => true]));
    $this->patchJson($url)->assertForbidden();
    expect(DB::table('storefront_settings')->where('id', 1)->value('hero_item_id'))->toBe($first->id);
    $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
    $this->patchJson($url)->assertOk()->assertJsonPath('hero_item_id', $next->id);
    $this->getJson('/api/v1/store/catalog')->assertJsonPath('hero_item_id', $next->id);
});

it('rejects hidden missing-image and deleted selections', function (): void {
    $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
    $hidden = ItemDetail::factory()->create(['status' => false, 'img' => '/hidden.png']);
    $noImage = ItemDetail::factory()->create(['status' => true, 'img' => null]);
    $deleted = ItemDetail::factory()->create(['status' => true, 'img' => '/deleted.png']);
    $deleted->delete();
    foreach ([$hidden, $noImage] as $item) {
        $this->patchJson('/api/v1/admin/inventory/'.$item->id.'/hero')->assertUnprocessable();
    }
    $this->patchJson('/api/v1/admin/inventory/'.$deleted->id.'/hero')->assertNotFound();
    $this->getJson('/api/v1/store/catalog')->assertJsonPath('hero_item_id', null);
});

it('never selects another product when the hero is hidden or deleted', function (): void {
    $hero = ItemDetail::factory()->create(['status' => true, 'img' => '/hero.png']);
    ItemDetail::factory()->create(['status' => true, 'img' => '/other.png']);
    DB::table('storefront_settings')->where('id', 1)->update(['hero_item_id' => $hero->id]);
    $hero->update(['status' => false]);
    $this->getJson('/api/v1/store/catalog')->assertOk()->assertJsonPath('hero_item_id', $hero->id)->assertJsonCount(1, 'items');
    $hero->delete();
    $this->getJson('/api/v1/store/catalog')->assertOk()->assertJsonPath('hero_item_id', $hero->id)->assertJsonCount(1, 'items');
});
