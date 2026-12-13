<details class="system-info" id="scenarioSystemInfo">
    <summary aria-label="{{ $locale === 'ka' ? 'A–F სისტემის შესახებ' : 'About the A–F system' }}">?</summary>
    <div class="system-info-body" role="note">
        <p>{{ $locale === 'ka'
            ? 'ეს არის ჩვენი შიდა ანალიტიკური სისტემა, რომელიც აფასებს ბაზრის ვოლუმისა და კოეფიციენტების დინამიკას. A დონე ნიშნავს ყველაზე სუფთა და საიმედო სიგნალს, ხოლო D დონე — ყველაზე სარისკოს. ჩვენ არ ვაკეთებთ გარანტირებულ პროგნოზებს, არამედ ვაჩვენებთ ბაზრის ლოგიკურ სცენარებს.'
            : 'This is our internal analytical system that evaluates market volume and odds dynamics. Level A means the cleanest and most reliable signal, while Level D means the riskiest. We do not make guaranteed predictions, but rather show you the logical market scenarios.' }}</p>
    </div>
</details>
<script>
(() => {
    const info = document.getElementById('scenarioSystemInfo');
    if (!info) return;
    info.addEventListener('pointerenter', (event) => {
        if (event.pointerType === 'mouse') info.open = true;
    });
    info.addEventListener('pointerleave', (event) => {
        if (event.pointerType === 'mouse' && !info.contains(document.activeElement)) info.open = false;
    });
    info.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            info.open = false;
            info.querySelector('summary').focus();
        }
    });
})();
</script>
