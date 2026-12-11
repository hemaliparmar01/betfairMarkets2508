@auth('customers')
    @once
        <div id="alert-popup-container" data-popups-url="{{ route('notifications.popups') }}" data-since="{{ now()->timestamp }}" data-customer-id="{{ auth('customers')->id() }}" data-popup-enabled="{{ auth('customers')->user()->popup_enabled ? '1' : '0' }}" data-preferences-url="{{ route('notifications.update') }}" aria-live="polite" aria-relevant="additions"></div>
        @vite('resources/users/js/platformAlerts.js')
    @endonce
@endauth
