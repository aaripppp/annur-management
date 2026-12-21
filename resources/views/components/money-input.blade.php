@props([
    'model',
    'value' => '',
    'label' => null,
    'id' => null,
    'placeholder' => '0',
    'prefix' => 'Rp',
    'maxDecimals' => 2,
    'disabled' => false,
    'readonly' => false,
])

@php
    $inputId = $id ?? 'money-input-'.str_replace(['.', '[', ']'], ['-', '-', ''], $model);
    $maxDecimals = (int) $maxDecimals;
    $jsonFlags = JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP;
    $valueJson = json_encode((string) $value, $jsonFlags);
    $modelJson = json_encode($model, $jsonFlags);
@endphp

<div
    x-data='{
        raw: {!! $valueJson !!},
        display: "",
        intDigits: "",
        decDigits: "",
        decimalStarted: false,
        invalid: false,
        maxDecimals: {{ $maxDecimals }},
        readOnly: {{ $readonly ? 'true' : 'false' }},
        setFromRaw(value) {
            let text = String(value ?? "").trim();

            if (text === "") {
                this.intDigits = "";
                this.decDigits = "";
                this.decimalStarted = false;
                this.invalid = false;
                this.raw = "";
                this.display = "";
                return;
            }

            text = text.replace(/^rp\.?\s*/i, "").replace(/\s+/g, "");

            if (!/^[0-9.,]+$/.test(text)) {
                this.raw = text;
                this.display = text;
                this.intDigits = "";
                this.decDigits = "";
                this.decimalStarted = false;
                this.invalid = true;
                return;
            }

            this.invalid = false;

            const endsWithSeparator = /[.,]$/.test(text);
            const lastSeparator = Math.max(text.lastIndexOf(","), text.lastIndexOf("."));
            let before = text;
            let fraction = "";
            let hasDecimal = false;

            if (lastSeparator >= 0) {
                const candidate = text.slice(lastSeparator + 1);
                const heading = text.slice(0, lastSeparator);

                if (/^\d{1,2}$/.test(candidate) && /\d/.test(heading)) {
                    hasDecimal = true;
                    before = heading;
                    fraction = candidate;
                }
            }

            let decDigits = fraction.replace(/\D/g, "").slice(0, this.maxDecimals);

            if (decDigits !== "" && /^0+$/.test(decDigits)) {
                decDigits = "";
            }

            this.intDigits = before.replace(/\D/g, "").replace(/^0+(?=\d)/, "");
            this.decDigits = decDigits;
            this.decimalStarted = endsWithSeparator || (hasDecimal && decDigits !== "");

            if (this.decimalStarted && this.intDigits === "") {
                this.intDigits = "0";
            }

            this.raw = this.canonical();
            this.syncDisplay();
        },
        canonical() {
            if (this.intDigits === "" && this.decDigits === "") {
                return "";
            }

            const integer = this.intDigits === "" ? "0" : this.intDigits;

            return this.decDigits === "" ? integer : integer + "." + this.decDigits;
        },
        grouped() {
            return this.intDigits.replace(/\B(?=(\d{3})+(?!\d))/g, ".");
        },
        syncDisplay() {
            this.display = this.intDigits === ""
                ? (this.decimalStarted ? "0," + this.decDigits : "")
                : this.grouped() + (this.decimalStarted ? "," + this.decDigits : "");

            this.$nextTick(() => {
                const input = this.$refs.input;

                if (! input) {
                    return;
                }

                const position = String(this.display).length;

                try {
                    input.setSelectionRange(position, position);
                } catch (error) {
                    // Input tanpa dukungan seleksi (mis. disabled) diabaikan.
                }
            });
        },
        push() {
            this.raw = this.invalid ? this.raw : this.canonical();
            this.$wire.set({!! $modelJson !!}, this.raw, false);
        },
        hasSelection() {
            const input = this.$refs.input;

            return input && input.selectionStart !== input.selectionEnd;
        },
        addDigit(digit) {
            if (this.invalid) {
                this.raw += digit;
                this.display = this.raw;
                this.push();

                return;
            }

            if (this.hasSelection()) {
                this.intDigits = "";
                this.decDigits = "";
                this.decimalStarted = false;
            }

            if (this.decimalStarted) {
                if (this.decDigits.length >= this.maxDecimals) {
                    return;
                }

                this.decDigits += digit;
            } else {
                if (this.intDigits === "0") {
                    this.intDigits = "";
                }

                this.intDigits += digit;
                this.intDigits = this.intDigits.replace(/^0+(?=\d)/, "");
            }

            this.syncDisplay();
            this.push();
        },
        startDecimal() {
            if (this.invalid) {
                this.raw += ",";
                this.display = this.raw;
                this.push();

                return;
            }

            if (this.decimalStarted) {
                return;
            }

            this.decimalStarted = true;

            if (this.intDigits === "") {
                this.intDigits = "0";
            }

            this.syncDisplay();
            this.push();
        },
        backspace() {
            if (this.invalid) {
                this.raw = this.raw.slice(0, -1);
                this.display = this.raw;

                if (this.raw === "") {
                    this.invalid = false;
                    this.intDigits = "";
                    this.decDigits = "";
                    this.decimalStarted = false;
                }

                this.push();

                return;
            }

            if (this.hasSelection()) {
                this.clear();

                return;
            }

            if (this.decDigits !== "") {
                this.decDigits = this.decDigits.slice(0, -1);
            } else if (this.decimalStarted) {
                this.decimalStarted = false;
            } else {
                this.intDigits = this.intDigits.slice(0, -1);
            }

            this.syncDisplay();
            this.push();
        },
        clear() {
            this.intDigits = "";
            this.decDigits = "";
            this.decimalStarted = false;
            this.invalid = false;
            this.syncDisplay();
            this.push();
        },
        onKeydown(event) {
            if (this.readOnly) {
                return;
            }

            if (event.metaKey || event.ctrlKey || event.altKey) {
                return;
            }

            if (event.key === "Backspace") {
                event.preventDefault();
                this.backspace();

                return;
            }

            if (event.key === "Delete") {
                event.preventDefault();

                if (this.hasSelection()) {
                    this.clear();
                }

                return;
            }

            if (/^[0-9]$/.test(event.key)) {
                event.preventDefault();
                this.addDigit(event.key);

                return;
            }

            if (event.key === "," || event.key === ".") {
                event.preventDefault();
                this.startDecimal();
            }
        },
        onInput(event) {
            if (this.readOnly) {
                return;
            }

            if (event.target.value === this.display) {
                return;
            }

            this.setFromRaw(event.target.value);
            this.push();
        },
        onPaste(event) {
            event.preventDefault();

            if (this.readOnly) {
                return;
            }

            const text = (event.clipboardData || window.clipboardData).getData("text");

            this.setFromRaw(text);
            this.push();
        },
        init() {
            this.setFromRaw(this.raw);

            this.$wire.$watch({!! $modelJson !!}, (value) => {
                if (value === this.raw) {
                    return;
                }

                this.setFromRaw(value);
            });
        },
    }'
    @class(['space-y-1', 'opacity-60' => $disabled])
>
    @if ($label !== null)
        <label for="{{ $inputId }}" class="block text-label-sm text-on-surface-variant">{{ $label }}</label>
    @endif

    <div class="relative mt-1">
        <span class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3 text-body-md text-on-surface-variant">{{ $prefix }}</span>
        <input
            id="{{ $inputId }}"
            x-ref="input"
            type="text"
            inputmode="decimal"
            autocomplete="off"
            :value="display"
            x-on:input="onInput($event)"
            x-on:keydown="onKeydown($event)"
            x-on:paste="onPaste($event)"
            placeholder="{{ $placeholder }}"
            @if ($disabled) disabled @endif
            @if ($readonly) readonly @endif
            {{ $attributes->merge(['class' => 'w-full rounded-lg border-outline-variant py-2 pl-10 pr-3 text-right font-numeric-data focus:border-primary focus:ring-primary disabled:bg-surface-container-low disabled:text-on-surface-variant']) }}
        >
    </div>

    @error($model)
        <p class="text-body-sm text-error">{{ $message }}</p>
    @enderror
</div>
