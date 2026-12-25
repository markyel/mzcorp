<div hidden x-data="{
        timer: null,
        typedAt: 0,
        init() { this.timer = setInterval(() => this.tick(), {{ \App\Livewire\Requests\SupplierNewsWatch::EVERY_SECONDS * 1000 }}); },
        destroy() { clearInterval(this.timer); },
        tick() {
            if (! document.hidden && Date.now() - this.typedAt > 20000) { this.$wire.check(); }
        },
    }" x-on:keydown.window="typedAt = Date.now()"></div>
