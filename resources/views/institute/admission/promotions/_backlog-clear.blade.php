{{-- Pending backlogs of $student with a "cleared" tick per subject. Ticks are sent with the promote form (clear_backlog_ids[]). --}}
@if($student->pendingBacklogs->isNotEmpty())
<div class="mt-1" style="font-size:11px;">
    <span class="badge bg-danger bg-opacity-10 text-danger border border-danger-subtle">Backlog</span>
    @foreach($student->pendingBacklogs as $b)
    <label class="d-block mb-0 text-danger">
        <input type="checkbox" class="form-check-input clear-backlog-cb me-1" value="{{ $b->id }}">{{ $b->subject?->name ?? 'Subject' }}
        <span class="text-muted">— tick if cleared</span>
    </label>
    @endforeach
</div>
@endif
