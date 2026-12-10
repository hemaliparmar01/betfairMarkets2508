<form id="{{ $formId }}" method="POST" action="{{ route($bulkRoute) }}" data-bulk-delete data-confirm="{{ __($confirmation) }}" class="flex flex-wrap items-center gap-3 border-b p-5 theme-border">
    @csrf
    @method('DELETE')
    <input type="hidden" name="confirm" value="1">
    <button type="submit" class="rounded-xl px-4 py-2 text-sm font-semibold theme-chip-danger-strong">{{ __('Delete selected') }} (<span data-selection-count="{{ $formId }}">0</span>)</button>
    <span class="text-sm theme-text-muted">{{ __('Select records on this page.') }}</span>
</form>
@if ($errors->any())
    <div role="alert" class="p-5 theme-chip-danger-strong">{{ $errors->first() }}</div>
@endif
@once
<script>
(() => {
    document.addEventListener('change', event => {
        const checkbox = event.target;
        if (!checkbox.matches('[data-bulk-checkbox], [data-bulk-all]')) return;
        const formId = checkbox.getAttribute('form');
        const selected = [...document.querySelectorAll('[data-bulk-checkbox]')].filter(item => item.getAttribute('form') === formId);
        if (checkbox.hasAttribute('data-bulk-all')) selected.forEach(item => { item.checked = checkbox.checked; });
        const count = selected.filter(item => item.checked).length;
        document.querySelectorAll('[data-selection-count]').forEach(item => { if (item.dataset.selectionCount === formId) item.textContent = String(count); });
        document.querySelectorAll('[data-bulk-all]').forEach(item => {
            if (item.getAttribute('form') !== formId) return;
            item.checked = count > 0 && count === selected.length;
            item.indeterminate = count > 0 && count < selected.length;
        });
    });
    document.addEventListener('submit', event => {
        const form = event.target;
        if (form.matches('[data-bulk-delete]') && (!new FormData(form).getAll('ids[]').length || !window.confirm(form.dataset.confirm))) event.preventDefault();
    });
})();
</script>
@endonce
