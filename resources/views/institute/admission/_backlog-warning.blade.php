{{-- Backlog warning for $student (no fee attached). Pass 'showBacklogHistory' => true to also list cleared backlogs. --}}
@php
    $openBacklogs = $student->pendingBacklogs()->with('subject')->get();
    $clearedBacklogs = !empty($showBacklogHistory)
        ? $student->backlogs()->whereNotNull('cleared_at')->with('subject')->get()
        : collect();
@endphp
@if($openBacklogs->isNotEmpty())
<div class="alert alert-danger border-0 shadow-sm py-2 mb-3">
    <div class="fw-semibold small"><i class="bi bi-journal-x me-1"></i>Backlog pending in {{ $openBacklogs->count() }} subject(s) — no fee is charged for it</div>
    <div class="small">
        @foreach($openBacklogs as $b)
            <span class="badge bg-danger bg-opacity-10 text-danger border border-danger-subtle me-1">
                {{ $b->subject?->name ?? 'Subject' }}@if($b->subject?->code) ({{ $b->subject->code }})@endif
                @if($b->year_number) · Year {{ $b->year_number }}@endif
            </span>
        @endforeach
    </div>
</div>
@endif
@php
    $subjectDrops = !empty($showBacklogHistory) ? $student->subjectDrops()->with(['subject', 'session'])->get() : collect();
@endphp
@if($subjectDrops->isNotEmpty())
<div class="small text-muted mb-3">
    <i class="bi bi-dash-circle text-warning me-1"></i>Subjects dropped:
    @foreach($subjectDrops as $d)
        <span class="badge bg-warning bg-opacity-10 text-warning-emphasis border border-warning-subtle me-1">
            {{ $d->subject?->name ?? 'Subject' }}@if($d->year_number) · Year {{ $d->year_number }}@endif · {{ $d->session?->name ?? '—' }}@if($d->dropped_by) · {{ $d->dropped_by }}@endif
        </span>
    @endforeach
</div>
@endif
@if($clearedBacklogs->isNotEmpty())
<div class="small text-muted mb-3">
    <i class="bi bi-journal-check text-success me-1"></i>Backlog cleared:
    @foreach($clearedBacklogs as $b)
        <span class="badge bg-success bg-opacity-10 text-success border border-success-subtle me-1">
            {{ $b->subject?->name ?? 'Subject' }} · {{ $b->cleared_at->format('d M Y') }}@if($b->cleared_by) · {{ $b->cleared_by }}@endif
        </span>
    @endforeach
</div>
@endif
