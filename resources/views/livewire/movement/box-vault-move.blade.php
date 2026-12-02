<div>
    <x-ui.button variant="secondary" wire:click="openBoxMove">Move box</x-ui.button>
    <x-ui.modal wire:model="showBoxMove" title="Move box" submit="confirmMove" max-width="md">
        <div class="space-y-4">
            <x-ui.field label="Direction" for="box-move-direction" error="direction">
                <select id="box-move-direction" wire:model.live="direction" class="rj-select">
                    <option value="to_counter">Move to a counter or display</option>
                    <option value="to_vault">Return to its home vault</option>
                </select>
            </x-ui.field>
            @if ($direction === 'to_counter')
                <x-ui.field label="Destination" for="box-move-destination" error="locationId">
                    <select id="box-move-destination" wire:model="locationId" class="rj-select">
                        <option value="">Choose a location</option>
                        @foreach ($floorLocations as $location)
                            <option value="{{ $location->id }}">{{ $location->name }}</option>
                        @endforeach
                    </select>
                </x-ui.field>
            @endif
            <x-ui.field label="Total weight (g)" for="box-move-weight" error="referenceWeight" hint="Saved in the movement history for reference.">
                <input id="box-move-weight" type="text" inputmode="decimal" wire:model="referenceWeight" class="rj-input">
            </x-ui.field>
        </div>
        <x-slot:footer>
            <x-ui.button variant="ghost" x-on:click="show = false">Cancel</x-ui.button>
            <x-ui.button type="submit">Record movement</x-ui.button>
        </x-slot:footer>
    </x-ui.modal>
</div>
