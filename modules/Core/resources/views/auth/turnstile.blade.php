{{-- Cloudflare Turnstile (#78). Its managed mode usually passes without the visitor doing anything. --}}
<div>
    <div class="cf-turnstile" data-sitekey="{{ config('bms.turnstile_site_key') }}" data-language="en-AU"></div>
    @error(\Modules\Core\Security\Turnstile::FIELD)
        <p class="mt-1 text-sm text-red-700">{{ $message }}</p>
    @enderror
</div>
@once
    @push('scripts')
        <script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
    @endpush
@endonce
