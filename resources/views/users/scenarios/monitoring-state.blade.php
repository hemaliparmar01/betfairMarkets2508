<div class="match-card scenario-monitoring" role="status" aria-live="polite">
    <div class="scenario-monitoring-heading"><span class="scenario-monitoring-dot" aria-hidden="true"></span>
        <span>{{ ($monitoringActive ?? false)
            ? ($ka ? 'ბაზრის მონიტორინგი მიმდინარეობს' : 'Monitoring market conditions')
            : ($ka ? 'მომავალი ანალიტიკური ხედვების მოლოდინში' : 'Awaiting upcoming analytical views') }}</span>
    </div>
    <p>{{ $ka
        ? 'გამოქვეყნებული ხედვები ჯერ არ არის. ახალი ანალიტიკური ხედვები ავტომატურად გამოჩნდება მატჩების მოახლოებისას, როცა დროის, მოცულობისა და მონაცემების პირობები დაკმაყოფილდება და ანალიზი მზად იქნება.'
        : 'No published views yet. New analytical views appear automatically as matches approach, once timing, volume and data criteria are met and the analysis is ready.' }}</p>
    <p class="scenario-monitoring-checked">{{ $ka ? 'ხედვები ბოლოს შემოწმდა' : 'Views last checked' }}: <time datetime="{{ $checkedAt ?? now()->toIso8601String() }}">{{ \Carbon\CarbonImmutable::parse($checkedAt ?? now())->timezone(getCurrentUserTimezone())->format('H:i:s') }}</time> · {{ getCurrentUserTimezone() }}</p>
</div>
