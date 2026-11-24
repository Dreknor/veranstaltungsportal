{{--
    Sternebewertung 1–5 als Radiogruppe (funktioniert auch ohne JavaScript, per Tastatur mit Pfeiltasten).
    Alpine füllt die Sterne bis zur Auswahl bzw. zum Mauszeiger und nennt die Auswahl als Text.
    Die graue Grundfarbe sitzt am Container, aktive Sterne bekommen nur text-ink – so überschreibt
    keine feste Klasse die gebundene (stehen beide Farbklassen am selben Element, gewinnt im CSS
    text-line-strong). Darum hier keine statische Farbklasse am <span> setzen.
--}}
@props([
    'name' => 'rating',
    'label' => 'Bewertung',
    'hint' => null,
    'value' => null,
    'required' => true,
])

@php
    $id = 'star-rating-' . \Illuminate\Support\Str::slug($name);
    $current = (int) old($name, $value ?? 0);
    $texts = [1 => 'schlecht', 2 => 'eher schlecht', 3 => 'in Ordnung', 4 => 'gut', 5 => 'sehr gut'];
@endphp

<fieldset {{ $attributes->class('m-0 min-w-0 border-0 p-0') }} x-data="{ rating: {{ $current }}, hover: 0, texts: @js($texts) }"
    @if ($hint) aria-describedby="{{ $id }}-hint" @endif>
    <x-ui.label as="legend" :required="$required">{{ $label }}</x-ui.label>
    @if ($hint)
        <x-ui.hint :id="$id . '-hint'" class="mt-0 mb-2">{{ $hint }}</x-ui.hint>
    @endif
    <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
        <div class="flex gap-1 text-line-strong" @mouseleave="hover = 0">
            @for ($i = 1; $i <= 5; $i++)
                <label @mouseenter="hover = {{ $i }}"
                    class="inline-flex h-11 w-11 cursor-pointer items-center justify-center rounded-control has-focus-visible:outline-2 has-focus-visible:outline-offset-2 has-focus-visible:outline-ink">
                    <input type="radio" name="{{ $name }}" value="{{ $i }}" class="sr-only"
                        x-model.number="rating" @checked($current === $i) @required($required && $i === 1)>
                    <span aria-hidden="true" class="transition-colors duration-150"
                        :class="(hover || rating) >= {{ $i }} ? 'text-ink' : ''">
                        <x-icon.star-filled class="h-7 w-7" />
                    </span>
                    <span class="sr-only">{{ $i }} von 5 Sternen – {{ $texts[$i] }}</span>
                </label>
            @endfor
        </div>
        <p class="m-0 text-small text-muted" aria-hidden="true"
            x-text="(hover || rating) ? (hover || rating) + ' von 5 – ' + texts[hover || rating] : 'Bitte Sterne wählen'">
            {{ $current ? $current . ' von 5 – ' . $texts[$current] : 'Bitte Sterne wählen' }}
        </p>
    </div>
    <x-ui.field-error :name="$name" />
</fieldset>
