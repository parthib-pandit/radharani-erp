<div>
    <x-ui.modal wire:model="show" title="Reassign pieces" submit="reassign" max-width="md">
        @unless ($fixedTarget)
            <x-ui.field label="Choose a box or packet" for="reassign-target" error="target">
                <select id="reassign-target" wire:model.live="target" class="rj-select">
                    <option value="">Choose one</option>
                    <optgroup label="Boxes">
                        @foreach ($boxes as $box)
                            <option value="box:{{ $box->id }}">{{ $box->code }}</option>
                        @endforeach
                    </optgroup>
                    <optgroup label="Packets">
                        @foreach ($packets as $packet)
                            <option value="packet:{{ $packet->id }}">{{ $packet->code }}{{ $packet->box ? ' · ' . $packet->box->code : '' }}</option>
                        @endforeach
                    </optgroup>
                </select>
            </x-ui.field>
        @endunless
        @if ($container)
            <div class="rj-review-alert mt-3" role="status">
                <p class="font-bold">{{ $container->code }} · {{ $eligible }} eligible pieces</p>
                <p>These pieces will go to Unassigned Items. The packets stay in place. Each piece’s history will show where it came from.</p>
                @if ($blocked)
                    <p class="mt-2 font-semibold">{{ $blocked }} pieces will stay in their packets because they are reserved, awaiting review, or outside the vault.</p>
                @endif
            </div>
        @endif
        <x-slot:footer>
            <x-ui.button variant="ghost" x-on:click="show = false">Cancel</x-ui.button>
            <x-ui.button type="submit" :disabled="! $eligible">Move to Unassigned Items</x-ui.button>
        </x-slot:footer>
    </x-ui.modal>
</div>
