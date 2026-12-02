<?php

namespace App\Livewire\Stock;

use App\Models\Location;
use App\Models\Movement\Movement;
use App\Models\Stock\Box;
use App\Models\Stock\Item;
use App\Models\Stock\Packet;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

class ReassignContainer extends Component
{
    public bool $show = false;

    public string $target = '';

    #[Locked]
    public bool $fixedTarget = false;

    #[On('open-stock-reassign')]
    public function open(string $target = ''): void
    {
        $this->authorizeStock();
        $this->resetValidation();
        $this->target = $target;
        $this->fixedTarget = $target !== '';
        $this->show = true;
    }

    public function reassign(): void
    {
        $this->authorizeStock();
        $container = $this->container();
        if (! $container) {
            $this->addError('target', 'Choose a box or packet first.');
            return;
        }

        [$moved, $kept] = DB::transaction(function () use ($container) {
            $container = $container->newQuery()->lockForUpdate()->findOrFail($container->id);
            $items = $this->items($container)->where('status', '!=', 'sold')->orderBy('id')->lockForUpdate()->get();
            $moved = 0;
            foreach ($items as $item) {
                if ($item->status !== 'in_stock') {
                    continue;
                }
                $last = Location::latestVaultMove('item', $item->id);
                if ($last?->movement_type === 'vault_out') {
                    continue;
                }

                // A container's return can supersede an earlier individual checkout.
                // Preserve that return once the piece leaves the container's movement history.
                if ($last && $last->trackable_type !== 'item') {
                    $own = Movement::where('trackable_type', 'item')->where('trackable_id', $item->id)
                        ->whereIn('movement_type', Movement::PAIRS['vault'])->latest('id')->first();
                    if ($own?->movement_type === 'vault_out') {
                        Movement::create([
                            'trackable_type' => 'item',
                            'trackable_id' => $item->id,
                            'movement_type' => 'vault_in',
                            'location_id' => Location::vaultOfPlace($last->location_id) ?? Location::vaultOf('item', $item->id),
                            'purpose_label' => 'Vault return recorded during reassignment',
                            'user_id' => auth()->id(),
                        ]);
                    }
                }

                $item->update(['packet_id' => null]);
                $moved++;
            }
            if ($container instanceof Box && $moved) {
                activity('stock')->performedOn($container)->causedBy(auth()->user())
                    ->event('reassigned')->withProperties(['pieces' => $moved])->log('Box pieces unassigned');
            }

            return [$moved, $items->count() - $moved];
        }, 3);

        $this->show = false;
        $this->dispatch('stock-reassigned');
        $message = "{$moved} piece(s) moved to Unassigned Items.";
        if ($kept) {
            $message .= " {$kept} piece(s) stayed in their packets because they are reserved, awaiting review, or outside the vault.";
        }
        $this->dispatch('toast', message: $message, type: $kept || ! $moved ? 'warning' : 'success');
    }

    private function authorizeStock(): void
    {
        abort_unless(auth()->user()?->can('stock.manage'), 403);
    }

    private function container(): Box|Packet|null
    {
        [$type, $id] = array_pad(explode(':', $this->target, 2), 2, '');
        if (! ctype_digit($id)) {
            return null;
        }

        return match ($type) {
            'box' => Box::find($id),
            'packet' => Packet::find($id),
            default => null,
        };
    }

    private function items(Box|Packet $container): Builder
    {
        return $container instanceof Box
            ? Item::whereIn('packet_id', $container->packets()->select('id'))
            : Item::where('packet_id', $container->id);
    }

    public function render()
    {
        $container = $this->show ? $this->container() : null;
        $items = $container ? $this->items($container)->where('status', '!=', 'sold')->get() : collect();
        $eligible = $items->filter(fn (Item $item) => $item->status === 'in_stock' && Location::isInVault($item))->count();

        return view('livewire.stock.reassign-container', [
            'container' => $container,
            'eligible' => $eligible,
            'blocked' => $items->count() - $eligible,
            'boxes' => $this->show && ! $this->fixedTarget ? Box::orderBy('code')->get() : collect(),
            'packets' => $this->show && ! $this->fixedTarget ? Packet::with('box')->orderBy('code')->get() : collect(),
        ]);
    }
}
