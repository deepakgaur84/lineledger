    <div class="footer">
        {{-- Same registration lines as the Classic and Airy layouts (upstream's shared partial; honours the Footer / under-title setting). --}}
        @include('pdf.partials.sales-registration-numbers', ['at' => \App\Enums\RegistrationNumberPosition::Footer])
        @if (filled($invoice->customer_message))
            <div class="message">{{ $invoice->customer_message }}</div>
        @endif
        @if (filled($footerMessage))
            <div class="message">{{ $footerMessage }}</div>
        @endif
    </div>
