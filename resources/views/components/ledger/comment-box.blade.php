{{-- A comment box with an @mention picker: type @ to choose someone in the organization. --}}
@props(['names' => [], 'model' => 'comment', 'action' => 'addComment', 'test' => 'entry'])

<div class="flex items-end gap-2">
    <div class="relative flex-1"
        x-data="{
            names: @js($names),
            open: false, query: '', start: 0, el: null, active: 0,
            get matches() { const q = this.query.toLowerCase(); return this.names.filter(n => n.toLowerCase().split(' ').some(w => w.startsWith(q)) || n.toLowerCase().startsWith(q)).slice(0, 5) },
            detect(el) {
                this.el = el;
                const m = el.value.slice(0, el.selectionStart).match(/(^|\s)@([^\s@]*)$/);
                this.open = m !== null && this.names.length > 0;
                if (m) { this.query = m[2]; this.start = el.selectionStart - m[2].length - 1; this.active = 0; }
            },
            pick(name) {
                const el = this.el, end = el.selectionStart;
                el.value = el.value.slice(0, this.start) + '@' + name + ' ' + el.value.slice(end);
                const pos = this.start + name.length + 2;
                el.setSelectionRange(pos, pos);
                el.dispatchEvent(new Event('input', { bubbles: true }));
                el.focus();
                this.open = false;
            },
            key(e) {
                if (! this.open || this.matches.length === 0) return;
                if (e.key === 'ArrowDown') { this.active = (this.active + 1) % this.matches.length; e.preventDefault(); }
                else if (e.key === 'ArrowUp') { this.active = (this.active + this.matches.length - 1) % this.matches.length; e.preventDefault(); }
                else if ((e.key === 'Enter' && ! e.metaKey && ! e.ctrlKey) || e.key === 'Tab') { this.pick(this.matches[this.active]); e.preventDefault(); }
                else if (e.key === 'Escape') { this.open = false; e.stopPropagation(); e.preventDefault(); }
            },
        }"
        x-on:input="detect($event.target)"
        x-on:keydown="key($event)"
        x-on:click.outside="open = false">
        <flux:textarea wire:model="{{ $model }}" rows="2" resize="none" :placeholder="$names === [] ? __('Add a comment…') : __('Add a comment… type @ to ask someone')" x-on:keydown.meta.enter.prevent="$wire.{{ $action }}()" x-on:keydown.ctrl.enter.prevent="$wire.{{ $action }}()" data-test="{{ $test }}-comment-input" />
        <div x-show="open && matches.length" x-cloak class="absolute bottom-full left-0 z-10 mb-1 w-64 overflow-hidden rounded-lg border border-zinc-200 bg-white shadow-lg dark:border-zinc-700 dark:bg-zinc-800" data-test="mention-picker">
            <template x-for="(name, i) in matches" :key="name">
                <button type="button" class="block w-full px-3 py-2 text-left text-sm" :class="i === active ? 'bg-zinc-100 dark:bg-zinc-700' : ''" x-on:mousedown.prevent="pick(name)" x-text="'@' + name" data-test="mention-option"></button>
            </template>
        </div>
    </div>
    <flux:button variant="filled" wire:click="{{ $action }}" data-test="{{ $test }}-comment-add">{{ __('Post') }}</flux:button>
</div>
