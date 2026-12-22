{{-- "Existing student?" lookup. Rendered only when the wrapper view sets $existingSearchUrl. --}}
@if(!empty($existingSearchUrl))
<div class="card border-0 shadow-sm mb-3" id="existingStudentCard" style="border-left:4px solid #0ea5e9!important;">
    <div class="card-body py-2 px-3">
        <div class="d-flex flex-wrap align-items-center gap-3">
            <span class="fw-semibold small"><i class="bi bi-person-check text-info me-1"></i> Existing student of this institute?</span>
            <div class="form-check form-check-inline mb-0">
                <input class="form-check-input" type="radio" name="is_existing_student" id="exStuNo" value="0" checked>
                <label class="form-check-label small" for="exStuNo">No</label>
            </div>
            <div class="form-check form-check-inline mb-0">
                <input class="form-check-input" type="radio" name="is_existing_student" id="exStuYes" value="1">
                <label class="form-check-label small" for="exStuYes">Yes</label>
            </div>
        </div>

        <div id="exStuPanel" class="mt-2" style="display:none;">
            <div class="input-group input-group-sm" style="max-width:520px;">
                <input type="text" id="exStuQuery" class="form-control" maxlength="50"
                       placeholder="Student ID / Enrollment No / Form No / UIN" autocomplete="off">
                <button type="button" class="btn btn-info text-white" id="exStuSearchBtn"><i class="bi bi-search me-1"></i> Search</button>
            </div>
            <div class="small text-muted mt-1">Enter the exact number. Only personal details are filled — course, fees and session stay as per this new admission.</div>
            <div id="exStuMsg" class="small mt-2"></div>
            <div id="exStuResults" class="row g-2 mt-1"></div>
            <div id="exStuDue" class="alert alert-warning py-2 px-3 small mt-2 mb-0" style="display:none;"></div>
            <div id="exStuLinked" class="alert alert-success py-2 px-3 small mt-2 mb-0 d-flex justify-content-between align-items-center" style="display:none!important;">
                <span id="exStuLinkedText"></span>
                <button type="button" class="btn btn-sm btn-outline-secondary" id="exStuClear">Unlink</button>
            </div>
        </div>
        <input type="hidden" name="previous_student_id" id="previousStudentId" value="{{ old('previous_student_id', $qd['previous_student_id'] ?? ($pd['previous_student_id'] ?? ($formData['previous_student_id'] ?? ''))) }}">
    </div>
</div>

<script>
(function () {
    const URL_ = @json($existingSearchUrl);
    const DUE_URL = @json($existingDueUrl ?? null);
    const form = document.currentScript.closest('form');
    const yes = document.getElementById('exStuYes'), no = document.getElementById('exStuNo');
    const panel = document.getElementById('exStuPanel');
    const q = document.getElementById('exStuQuery'), btn = document.getElementById('exStuSearchBtn');
    const msg = document.getElementById('exStuMsg'), results = document.getElementById('exStuResults');
    const linked = document.getElementById('exStuLinked'), linkedText = document.getElementById('exStuLinkedText');
    const hidden = document.getElementById('previousStudentId');
    const dueBox = document.getElementById('exStuDue');
    if (!form) return;

    // Heads-up only (never blocks): unpaid fees on the old record(s). Each record keeps its own wallet.
    async function showDue(id) {
        dueBox.style.display = 'none'; dueBox.replaceChildren();
        if (!DUE_URL || !id) return;
        try {
            const r = await fetch(DUE_URL + '?id=' + encodeURIComponent(id), { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
            if (!r.ok) return;
            const j = await r.json();
            if (!j.total || j.total <= 0 || hidden.value != id) return;
            const money = n => '\u20B9' + Number(n).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            const head = document.createElement('div'); head.className = 'fw-semibold';
            head.textContent = 'Pending due on previous admission(s): ' + money(j.total);
            dueBox.appendChild(head);
            j.items.forEach(it => {
                const d = document.createElement('div');
                d.textContent = (it.course || '\u2014') + ' \u00B7 ' + (it.session || '\u2014') + ' \u00B7 ' + it.student_uid + ' (' + (it.status || '') + '): ' + money(it.due);
                dueBox.appendChild(d);
            });
            const note = document.createElement('div'); note.className = 'text-muted mt-1';
            note.textContent = 'The new admission has its own separate wallet. Collect the old due from that student\u2019s own profile.';
            dueBox.appendChild(note);
            dueBox.style.display = '';
        } catch (e) { /* warning is best-effort */ }
    }

    const setMsg = (t, cls) => { msg.textContent = t; msg.className = 'small mt-2 ' + (cls || 'text-muted'); };
    const showLinked = (text) => {
        linkedText.textContent = text;
        linked.style.setProperty('display', text ? 'flex' : 'none', 'important');
    };
    const toggle = () => {
        panel.style.display = yes.checked ? '' : 'none';
        if (!yes.checked) { hidden.value = ''; showLinked(''); results.replaceChildren(); setMsg(''); dueBox.style.display = 'none'; dueBox.replaceChildren(); }
    };
    yes.addEventListener('change', toggle); no.addEventListener('change', toggle);
    if (hidden.value) { yes.checked = true; toggle(); showLinked('Linked to existing student record #' + hidden.value); showDue(hidden.value); }

    document.getElementById('exStuClear').addEventListener('click', () => { no.checked = true; toggle(); });

    const fire = el => {
        el.dispatchEvent(new Event('input', { bubbles: true }));
        el.dispatchEvent(new Event('change', { bubbles: true }));
    };

    // Case-insensitive: DB stores UPPERCASE (e.g. state/district) while dropdown options are Title-case.
    function setValue(el, val) {
        if (el.type === 'hidden' || el.type === 'file') return;
        if (el.type === 'checkbox') { el.checked = !!val; }
        else if (el.type === 'radio') { el.checked = (String(el.value).toLowerCase() === String(val).toLowerCase()); }
        else if (el.tagName === 'SELECT') {
            const want = String(val).trim().toLowerCase();
            const opt = Array.from(el.options).find(o => o.value.toLowerCase() === want || o.textContent.trim().toLowerCase() === want);
            if (!opt) return;
            el.value = opt.value;
        } else { el.value = val; }
        fire(el);
    }

    function fill(data, education) {
        const keys = Object.keys(data).filter(k => data[k] !== null && data[k] !== undefined && data[k] !== '');
        // "Same as permanent" unchecked first (its handler clears comm fields), checked last (it copies perm -> comm).
        const sameOff = data.comm_same_as_perm === false;
        const sameOn  = data.comm_same_as_perm === true;
        const rank = k => /_state$/.test(k) ? 1 : (/_district$/.test(k) ? 2 : 0);   // district options depend on state
        if (sameOff) form.querySelectorAll('[name="comm_same_as_perm"]').forEach(el => { if (el.checked) { el.checked = false; fire(el); } });
        keys.filter(k => k !== 'comm_same_as_perm').sort((a, b) => rank(a) - rank(b))
            .forEach(k => form.querySelectorAll('[name="' + k + '"]').forEach(el => setValue(el, data[k])));
        if (sameOn) form.querySelectorAll('[name="comm_same_as_perm"]').forEach(el => { el.checked = true; fire(el); });

        // Education rows are matched by exam name (10TH / 12TH / GRADUATION / OTHER).
        (education || []).forEach(e => {
            const examEl = Array.from(form.querySelectorAll('input[type="hidden"][name$="[exam_name]"]'))
                .find(i => String(i.value).toUpperCase() === String(e.exam_name || '').toUpperCase());
            if (!examEl) return;
            const prefix = examEl.name.replace(/\[exam_name\]$/, '');
            ['institute_name', 'education_stream', 'board_university', 'roll_number', 'passing_year',
             'district', 'division', 'obtained_marks', 'max_marks', 'percentage'].forEach(f => {
                if (e[f] === null || e[f] === undefined || e[f] === '') return;
                form.querySelectorAll('[name="' + prefix + '[' + f + ']"]').forEach(el => setValue(el, e[f]));
            });
        });
    }

    function showOldPhoto(url) {
        const img = document.getElementById('photoPreview'), ph = document.getElementById('photoPlaceholder');
        if (!url || !img) return;
        img.src = url; img.style.display = 'block';
        if (ph) ph.style.display = 'none';
    }

    function card(s) {
        const col = document.createElement('div'); col.className = 'col-md-6';
        const box = document.createElement('div'); box.className = 'border rounded p-2 d-flex gap-2 align-items-start bg-white';
        if (s.photo_url) {
            const img = document.createElement('img'); img.src = s.photo_url; img.alt = '';
            img.style.cssText = 'width:48px;height:56px;object-fit:cover;border-radius:4px;'; box.appendChild(img);
        }
        const info = document.createElement('div'); info.className = 'small flex-grow-1';
        const line = (t, cls) => { const d = document.createElement('div'); d.textContent = t; if (cls) d.className = cls; info.appendChild(d); };
        line(s.name, 'fw-semibold');
        line('Father: ' + (s.father_name || '—') + ' · Mother: ' + (s.mother_name || '—') + ' · DOB: ' + (s.dob || '—'));
        line('ID: ' + (s.student_uid || '—') + ' · Enroll: ' + (s.enrollment_no || '—'));
        // Active student: current year / semester. Any other status (passed_out, backlog, failed, dropped...): that status.
        const state = s.status === 'active'
            ? 'Active' + (s.year ? ' · ' + s.year : '') + (s.semester ? ' · Sem ' + s.semester : '')
            : (s.status || '').replace(/_/g, ' ').replace(/\b\w/g, c => c.toUpperCase());
        line((s.course || '—') + ' · ' + (s.session || '—') + ' · ' + state, 'text-muted');
        const use = document.createElement('button'); use.type = 'button'; use.className = 'btn btn-sm btn-success mt-1';
        use.textContent = 'Yes, this is the student';
        use.addEventListener('click', () => {
            fill(s.data, s.education); hidden.value = s.id; showOldPhoto(s.photo_url); showDue(s.id);
            showLinked('Details filled from ' + s.name + ' (' + s.student_uid + ').' + (s.photo_url ? ' Old photo will be reused unless you upload a new one.' : '') + ' Review and edit if needed.');
            results.replaceChildren(); setMsg('');
        });
        info.appendChild(use); box.appendChild(info); col.appendChild(box); return col;
    }

    async function search() {
        const term = q.value.trim();
        results.replaceChildren();
        if (term.length < 3) { setMsg('Enter at least 3 characters.', 'text-danger'); return; }
        setMsg('Searching…'); btn.disabled = true;
        try {
            const r = await fetch(URL_ + '?q=' + encodeURIComponent(term), { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
            if (!r.ok) throw new Error('HTTP ' + r.status);
            const j = await r.json();
            if (!j.students.length) { setMsg('No student found with this number.', 'text-danger'); return; }
            setMsg(j.students.length + ' record(s) found — confirm the right student:');
            j.students.forEach(s => results.appendChild(card(s)));
        } catch (e) { setMsg('Search failed. Please try again.', 'text-danger'); }
        finally { btn.disabled = false; }
    }
    btn.addEventListener('click', search);
    q.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); search(); } });
})();
</script>
@endif
