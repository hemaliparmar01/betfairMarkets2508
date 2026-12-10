<div aria-hidden="true" style="position:absolute;left:-10000px;width:1px;height:1px;overflow:hidden;">
    <label for="{{ $action }}-company-website">{{ __('Leave this field empty') }}</label>
    <input id="{{ $action }}-company-website" name="company_website" type="text" tabindex="-1" autocomplete="off" value="">
</div>
@if (config('services.turnstile.enabled'))
    <div class="cf-turnstile" data-sitekey="{{ config('services.turnstile.site_key') }}" data-action="{{ $action }}" data-theme="auto" data-size="flexible"></div>
    @once
        <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
    @endonce
@endif
@error('form_protection')
    <p role="alert" class="mt-2 text-sm theme-text-danger">{{ $message }}</p>
@enderror
