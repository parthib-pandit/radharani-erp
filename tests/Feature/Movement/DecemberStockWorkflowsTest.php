<?php

namespace Tests\Feature\Movement;

use App\Livewire\Cash\CashBookPage;
use App\Livewire\Movement\VaultCounterMove;
use App\Livewire\Stock\ItemForm;
use App\Livewire\Stock\PacketDetail;
use App\Livewire\Stock\ReassignContainer;
use App\Models\Cash\CashEntry;
use App\Models\Location;
use App\Models\Movement\Movement;
use App\Models\Stock\Box;
use App\Models\Stock\Item;
use App\Models\Stock\ItemCategory;
use App\Models\Stock\Packet;
use App\Models\User;
use App\Services\CashBook;
use App\Services\StockHistoryService;
use App\Services\StorefrontCatalog;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

class DecemberStockWorkflowsTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') === 'sqlite') {
            $this->markTestSkipped('Requires the migrated MySQL test database.');
        }

        $this->actingAs(User::role('owner')->first() ?? $this->markTestSkipped('Requires a seeded owner.'));
    }

    private function piece(Packet $packet, array $attributes = []): Item
    {
        return Item::create($attributes + [
            'packet_id' => $packet->id,
            'metal' => 'gold',
            'category' => 'Ring',
            'purity' => '22K',
            'weight' => 2,
            'making_type' => 'percentage',
            'making_value' => 12,
            'status' => 'in_stock',
        ]);
    }

    public function test_reassign_keeps_packets_and_records_removals(): void
    {
        $box = Box::create(['code' => 'DEC-BOX']);
        $packet = Packet::create(['code' => 'DEC-PACKET', 'box_id' => $box->id]);
        $piece = $this->piece($packet);
        $reserved = $this->piece($packet, ['status' => 'reserved']);

        $this->get(route('stock.boxes.show', $box))->assertOk()->assertSee('Move box')->assertSee('Reassign pieces');
        Livewire::test(ReassignContainer::class)->call('open', 'box:'.$box->id)
            ->assertSee('1 eligible pieces')->call('reassign');

        $this->assertSame($box->id, $packet->fresh()->box_id);
        $this->assertNull($piece->fresh()->packet_id);
        $this->assertSame('on_hold', $piece->fresh()->status);
        $this->assertSame($packet->id, $reserved->fresh()->packet_id);
        $this->assertTrue(app(StockHistoryService::class)->forBox($box)->contains('title', 'Box pieces unassigned'));
        $this->assertDatabaseHas('activity_log', ['subject_id' => $piece->id, 'subject_type' => Item::class, 'event' => 'updated']);
    }

    public function test_reassign_preserves_a_vault_return_that_was_recorded_on_the_box(): void
    {
        $box = Box::create(['code' => 'DEC-RETURNED']);
        $packet = Packet::create(['code' => 'DEC-RETURN-PACKET', 'box_id' => $box->id]);
        $piece = $this->piece($packet);
        Movement::create([
            'trackable_type' => 'item', 'trackable_id' => $piece->id, 'movement_type' => 'vault_out',
            'location_id' => Location::defaultFloor()->id, 'user_id' => auth()->id(),
        ]);
        Movement::create([
            'trackable_type' => 'box', 'trackable_id' => $box->id, 'movement_type' => 'vault_in',
            'location_id' => Location::vault()->id, 'user_id' => auth()->id(),
        ]);

        Livewire::test(ReassignContainer::class)->call('open', 'box:'.$box->id)->call('reassign');
        $piece->fresh()->update(['packet_id' => $this->packetId()]);

        $this->assertTrue(Location::isInVault($piece), 'The old individual checkout stays closed after regrouping.');
    }

    public function test_mrp_is_available_on_a_gold_piece_without_changing_live_pricing(): void
    {
        $packet = Packet::create(['code' => 'DEC-MRP']);
        $piece = $this->piece($packet);
        $pricing = app(\App\Services\PricingService::class);
        $price = $pricing->priceFor($piece);

        Livewire::test(ItemForm::class)->call('open', id: $piece->id)->assertSee('MRP')
            ->set('mrp', '3200')->call('save')->assertHasNoErrors();

        $this->assertEquals(3200, $piece->fresh()->mrp);
        $this->assertEquals($price, $pricing->priceFor($piece->fresh()));
    }

    public function test_box_movement_records_reference_weight_separately(): void
    {
        $box = Box::create(['code' => 'DEC-MOVE']);

        Livewire::test(VaultCounterMove::class, ['boxId' => $box->id])
            ->call('openBoxMove')->call('confirmMove')->assertHasErrors('referenceWeight')
            ->set('referenceWeight', '120.250')->call('confirmMove')->assertHasNoErrors()
            ->assertSet('showBoxMove', false);

        $movement = Movement::where('trackable_type', 'box')->where('trackable_id', $box->id)->sole();
        $this->assertSame('vault_out', $movement->movement_type);
        $this->assertEquals(Location::defaultFloor()->id, $movement->location_id);
        $this->assertEquals(120.25, $movement->reference_weight);
        $this->assertNull($movement->weight_at_dispatch);
        $this->assertContains('Recorded total weight 120.250 g', app(StockHistoryService::class)->forBox($box)->first()['meta']);
    }

    public function test_packet_can_apply_a_manual_rate_or_return_to_pricing_rules(): void
    {
        $packet = Packet::create(['code' => 'DEC-MAKING']);
        $piece = $this->piece($packet);
        $sold = $this->piece($packet, ['status' => 'sold']);

        Livewire::test(PacketDetail::class, ['packet' => $packet])->call('openMaking')
            ->set('makingType', 'flat_per_gram')->set('makingValue', '45')->call('saveMaking')->assertHasNoErrors();
        $this->assertEquals(45, $piece->fresh()->making_value);
        $this->assertSame('flat_per_gram', $piece->fresh()->making_type);
        $this->assertEquals(12, $sold->fresh()->making_value);

        Livewire::test(PacketDetail::class, ['packet' => $packet])->call('openMaking')
            ->set('makingMode', 'rules')->call('saveMaking')->assertHasNoErrors();
        $this->assertEquals(0, $piece->fresh()->making_value);
    }

    public function test_cash_reset_can_target_one_book_then_both_without_removing_history(): void
    {
        $cash = app(CashBook::class);
        $date = CashBook::today();
        $original = $cash->add('main', 'receipt', 100, $date, 'Test receipt');
        $cash->add('petty', 'receipt', 50, $date, 'Test petty receipt');
        $petty = $cash->balance('petty', $date);

        $page = Livewire::test(CashBookPage::class)->call('startReset')
            ->set('resetReason', 'Counted main till')->call('saveReset')->assertHasNoErrors();
        $this->assertEquals(0, $cash->balance('main', $date));
        $this->assertEquals($petty, $cash->balance('petty', $date));

        $cash->add('main', 'receipt', 10, $date, 'New cash');
        $page->call('startReset')->set('resetBook', 'both')->set('resetReason', 'Counted both tills')
            ->call('saveReset')->assertHasNoErrors();
        $this->assertEquals(0, $cash->balance('main', $date));
        $this->assertEquals(0, $cash->balance('petty', $date));
        $this->assertNotNull($original->fresh());
        $this->assertSame(2, CashEntry::where('note', 'Counted both tills')->where('is_balance_reset', true)->count());
    }

    public function test_coin_stock_is_aggregated_without_public_piece_records(): void
    {
        $category = ItemCategory::create(['metal' => 'gold', 'name' => 'Test 5g Coins', 'is_active' => true]);
        $packet = Packet::create(['code' => 'DEC-COINS']);
        $coin = $this->piece($packet, ['category_id' => $category->id, 'show_on_website' => true, 'web_name' => 'Private coin item']);
        $this->piece($packet, ['category_id' => $category->id]);
        $this->piece($packet, ['category_id' => $category->id, 'status' => 'reserved']);

        $payload = app(StorefrontCatalog::class)->payload();
        $this->assertSame(2, $payload['categories']->firstWhere('slug', $category->slug)['quantity']);
        $this->assertFalse($payload['products']->contains('category', $category->slug));
        $this->get(route('storefront.product', $coin->slug))->assertNotFound();
    }
}
