@if (\Illuminate\Support\Facades\Route::has('customers.session-status'))
@auth('customers')
<script>
(() => {
    let pending = false;
    let stopped = false;
    const check = async () => {
        if (pending || stopped || document.hidden) return;
        pending = true;
        try {
            const response = await fetch(@json(route('customers.session-status')), {
                headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store'
            });
            if ([401, 403, 419].includes(response.status)) {
                stopped = true;
                window.Echo?.disconnect();
                window.location.replace(@json(route('login')));
            }
        } catch {
            // A network interruption alone must not sign out a valid customer.
        } finally {
            pending = false;
        }
    };
    window.setInterval(check, 10000);
    document.addEventListener('visibilitychange', check);
    window.addEventListener('pageshow', check);
})();
</script>
@endauth

@endif
