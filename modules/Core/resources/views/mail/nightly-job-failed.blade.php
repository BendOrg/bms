<x-bend-mail why="You get this email as an operations address for BMS (BMS_OPS_EMAIL).">
The nightly job `{{ $job }}` on {{ $environment }} ({{ config('app.url') }}) ended with a failure at {{ $at }}.

Its error is in `storage/logs/laravel.log` on the server. A failed backup also leaves a `backup_failed` entry in the audit trail. Run the job again by hand over SSH once the cause is fixed (`php artisan {{ $job }}`).
</x-bend-mail>
