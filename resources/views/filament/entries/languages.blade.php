{{-- One tab per declared language: the versions the content has, and those it could have. --}}
<x-filament::tabs label="Languages" contained>
    @foreach ($languages as $language)
        <x-filament::tabs.item
            tag="a"
            :href="$language['url']"
            :active="$language['active']"
            :icon="$language['icon']"
            :badge="$language['badge']"
            :badge-color="$language['color']"
        >
            {{ $language['label'] }}
        </x-filament::tabs.item>
    @endforeach
</x-filament::tabs>
