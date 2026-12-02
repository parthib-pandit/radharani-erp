<ul class="mt-2 max-h-60 overflow-y-auto space-y-1">
    @foreach ($unusedCodes as $row)
        <li><strong>Row {{ $row['line'] }}</strong> ({{ $row['code'] }}) — No weight entered. This code is still available.</li>
    @endforeach
    @foreach ($reviewRows as $row)
        @php
            $issue = $importIssues[$row['line']] ?? null;
            $show = $includeUnselected ? ($issue || ! $row['include']) : ($row['errors'] || $row['duplicate']);
        @endphp
        @if ($show)
            <li><strong>Row {{ $row['line'] }}</strong> — {{ $issue ?? (implode('. ', $row['errors']) ?: ($row['duplicate'] ?? 'This row was not selected.')) }}</li>
        @endif
    @endforeach
</ul>
