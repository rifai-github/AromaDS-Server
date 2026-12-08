{{--
    Catatan #30/#31: form "Invoice Follow Up" yang dipakai bersama oleh
    - tab Activities detail invoice (modal, $invoice terisi), dan
    - menu Invoice - Follow Up (halaman pencarian, $invoiceChoices = daftar invoice outstanding).

    Parameter:
    - $formId           id unik form
    - $invoice          (opsional) invoice tujuan tetap
    - $invoiceChoices   (opsional) array ['id', 'label', 'received_by'] untuk pemilih invoice
    - $feedbackOptions  (opsional) pilihan Feedback; default Master Option "Invoice Follow Up Feedback"
    - $successMode      'timeline' (tambah ke timeline tab Activities) atau 'reload'
    - $showSubmit       tampilkan tombol simpan di dalam form (default true)
--}}
@php
    $feedbackOptions = $feedbackOptions ?? \App\Models\Finance\InvoiceFollowUp::feedbackOptions();
    $invoiceChoices = $invoiceChoices ?? null;
    $successMode = $successMode ?? 'reload';
    $showSubmit = $showSubmit ?? true;
    $defaultReceivedBy = isset($invoice) && $invoice ? (string) ($invoice->diterima_oleh ?? '') : '';
@endphp
<form id="{{ $formId }}" class="js-invoice-follow-up-form" novalidate
      data-store-url="{{ route('finance.invoice-follow-ups.store-for-invoice', '__INVOICE__') }}"
      data-success-mode="{{ $successMode }}">
    @if($invoiceChoices !== null)
        {{-- Tim 8 Des 2026: semua invoice hasil pencarian tampil sebagai centang; simpan = satu
             follow up per invoice yang dicentang. --}}
        <div class="mb-3">
            <div class="d-flex justify-content-between align-items-center mb-1">
                <span class="form-label fw-bold mb-0">Invoice <span class="text-danger">*</span></span>
                <label class="small mb-0"><input type="checkbox" class="form-check-input me-1 js-follow-up-invoice-all"> Pilih semua</label>
            </div>
            <div class="border rounded p-2" style="max-height: 240px; overflow-y: auto;">
                @foreach($invoiceChoices as $choice)
                    <div class="form-check">
                        <input type="checkbox" class="form-check-input js-follow-up-invoice-check" id="{{ $formId }}-invoice-{{ $choice['id'] }}"
                               value="{{ $choice['id'] }}" data-received-by="{{ $choice['received_by'] ?? '' }}">
                        <label class="form-check-label" for="{{ $formId }}-invoice-{{ $choice['id'] }}">{{ $choice['label'] }}</label>
                    </div>
                @endforeach
            </div>
        </div>
    @else
        <input type="hidden" name="invoice_id" value="{{ $invoice->id }}">
    @endif

    <div class="row">
        <div class="col-md-6 mb-3">
            <label class="form-label fw-bold" for="{{ $formId }}-date">Tanggal Follow Up <span class="text-danger">*</span></label>
            <input type="date" id="{{ $formId }}-date" name="follow_up_date" class="form-control" value="{{ now()->format('Y-m-d') }}" required>
        </div>
        <div class="col-md-6 mb-3">
            <label class="form-label fw-bold" for="{{ $formId }}-received-by">Diterima Oleh</label>
            <input type="text" id="{{ $formId }}-received-by" name="received_by" class="form-control js-follow-up-received-by"
                   maxlength="255" value="{{ $defaultReceivedBy }}" placeholder="Nama penerima hard/soft copy">
            <div class="form-text">Terisi dari "Diterima Oleh" di tab Other Info invoice; boleh diubah.</div>
        </div>
        <div class="col-md-6 mb-3">
            <label class="form-label fw-bold" for="{{ $formId }}-feedback">Feedback</label>
            <select id="{{ $formId }}-feedback" name="feedback_option_id" class="form-select">
                <option value="">-- Pilih Feedback --</option>
                @foreach($feedbackOptions as $option)
                    <option value="{{ $option->id }}">{{ $option->label ?: $option->option_name }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-6 mb-3">
            <label class="form-label fw-bold" for="{{ $formId }}-target">Target Date</label>
            <input type="date" id="{{ $formId }}-target" name="target_date" class="form-control">
        </div>
        <div class="col-12 mb-3">
            <label class="form-label fw-bold" for="{{ $formId }}-notes">Aktivitas <span class="text-danger">*</span></label>
            <textarea id="{{ $formId }}-notes" name="notes" class="form-control" rows="3" required placeholder="Catatan aktivitas follow up"></textarea>
        </div>
    </div>

    {{-- Bukan class "alert": layout menghapus semua .alert 5 detik setelah halaman dimuat. --}}
    <div class="d-none js-follow-up-errors border border-danger rounded text-danger bg-light p-2 mb-3" role="alert"></div>

    @if($showSubmit)
        <div class="text-end">
            <button type="submit" class="btn btn-primary js-follow-up-submit">
                <i class="fas fa-save me-1"></i> Simpan Follow Up
            </button>
        </div>
    @endif
</form>

@once
<script>
(function () {
    function notify(type, message) {
        if (typeof window.showNotification === 'function') {
            window.showNotification(type, message);
        } else {
            alert(message);
        }
    }

    function appendTimelineItem(item) {
        const timeline = document.querySelector('#activities .timeline');
        if (!timeline || !item) {
            return;
        }
        const empty = timeline.querySelector('.js-timeline-empty');
        if (empty) {
            empty.remove();
        }

        const wrapper = document.createElement('div');
        wrapper.className = 'activity-item d-flex gap-3 mb-4 pb-4 border-bottom';
        wrapper.innerHTML =
            '<div class="activity-icon"><span class="bg-primary bg-opacity-10 text-primary p-3 rounded-circle d-flex align-items-center justify-content-center" style="width: 50px; height: 50px;"><i class="fas fa-comment-dots fa-lg"></i></span></div>' +
            '<div class="activity-content flex-grow-1">' +
                '<div class="d-flex justify-content-between align-items-start mb-2"><div>' +
                    '<h6 class="fw-bold text-dark mb-1 js-title"></h6>' +
                    '<div class="text-muted small"><i class="fas fa-calendar me-1"></i> <span class="js-date"></span><span class="mx-2">|</span><i class="fas fa-user-circle me-1"></i> <span class="js-user"></span><span class="mx-2">|</span><i class="fas fa-clock me-1"></i> <span class="js-datetime"></span></div>' +
                '</div></div>' +
                '<div class="mt-2 p-3 bg-light rounded border-start border-primary border-4"><div class="small text-muted mb-1"><i class="fas fa-sticky-note me-1"></i> Catatan:</div><div style="white-space: pre-wrap;" class="js-notes"></div></div>' +
            '</div>';
        wrapper.querySelector('.js-title').textContent = item.title || 'Invoice Follow Up';
        wrapper.querySelector('.js-date').textContent = item.date || '';
        wrapper.querySelector('.js-user').textContent = item.performed_by || '';
        wrapper.querySelector('.js-datetime').textContent = item.datetime || '';
        wrapper.querySelector('.js-notes').textContent = item.notes || '';
        timeline.insertBefore(wrapper, timeline.firstChild);
    }

    document.addEventListener('change', function (event) {
        const form = event.target.closest('.js-invoice-follow-up-form');
        if (!form) {
            return;
        }
        if (event.target.classList.contains('js-follow-up-invoice-all')) {
            form.querySelectorAll('.js-follow-up-invoice-check').forEach(function (box) { box.checked = event.target.checked; });
        }
        if (!event.target.classList.contains('js-follow-up-invoice-check') && !event.target.classList.contains('js-follow-up-invoice-all')) {
            return;
        }
        // Diterima Oleh hanya diisi otomatis bila tepat satu invoice dicentang.
        const checked = form.querySelectorAll('.js-follow-up-invoice-check:checked');
        const receivedBy = form.querySelector('.js-follow-up-received-by');
        if (receivedBy && checked.length === 1) {
            receivedBy.value = checked[0].getAttribute('data-received-by') || '';
        }
    });

    document.addEventListener('submit', function (event) {
        const form = event.target.closest('.js-invoice-follow-up-form');
        if (!form) {
            return;
        }
        event.preventDefault();

        let errorBox = form.querySelector('.js-follow-up-errors');
        if (!errorBox) {
            errorBox = document.createElement('div');
            errorBox.className = 'd-none js-follow-up-errors border border-danger rounded text-danger bg-light p-2 mb-3';
            errorBox.setAttribute('role', 'alert');
            form.appendChild(errorBox);
        }
        errorBox.classList.add('d-none');
        errorBox.textContent = '';

        const checks = form.querySelectorAll('.js-follow-up-invoice-check');
        const invoiceIds = checks.length
            ? Array.from(checks).filter(function (box) { return box.checked; }).map(function (box) { return box.value; })
            : [(form.querySelector('[name="invoice_id"]') || {}).value].filter(Boolean);
        if (!invoiceIds.length) {
            errorBox.textContent = 'Pilih invoice yang akan di-follow up.';
            errorBox.classList.remove('d-none');
            return;
        }

        const submitButton = form.querySelector('.js-follow-up-submit')
            || document.querySelector('[form="' + form.id + '"].js-follow-up-submit');
        if (submitButton) {
            submitButton.disabled = true;
        }

        const tokenMeta = document.querySelector('meta[name="csrf-token"]');
        const postOne = function (invoiceId) {
            return fetch(form.getAttribute('data-store-url').replace('__INVOICE__', encodeURIComponent(invoiceId)), {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': tokenMeta ? tokenMeta.getAttribute('content') : ''
                },
                body: new FormData(form)
            }).then(function (response) {
                return response.json().catch(function () { return {}; }).then(function (data) {
                    return { ok: response.ok, data: data };
                });
            });
        };
        // Berurutan: berhenti di invoice pertama yang gagal, yang sudah tersimpan tetap tersimpan.
        invoiceIds.reduce(function (chain, invoiceId) {
            return chain.then(function (previous) {
                return previous && (!previous.ok || !previous.data.success) ? previous : postOne(invoiceId);
            });
        }, Promise.resolve(null))
            .then(function (result) {
                if (!result.ok || !result.data.success) {
                    const errors = result.data.errors ? Object.values(result.data.errors).flat() : [];
                    errorBox.textContent = errors.length ? errors.join(' ') : (result.data.message || 'Gagal menyimpan follow up.');
                    errorBox.classList.remove('d-none');
                    return;
                }

                notify('success', result.data.message || 'Follow up tersimpan.');
                if (form.getAttribute('data-success-mode') === 'timeline') {
                    appendTimelineItem(result.data.timeline_item);
                    const notes = form.querySelector('[name="notes"]');
                    const target = form.querySelector('[name="target_date"]');
                    const feedback = form.querySelector('[name="feedback_option_id"]');
                    if (notes) notes.value = '';
                    if (target) target.value = '';
                    if (feedback) feedback.value = '';
                    const modalEl = form.closest('.modal');
                    if (modalEl && window.bootstrap && window.bootstrap.Modal) {
                        window.bootstrap.Modal.getOrCreateInstance(modalEl).hide();
                    }
                } else {
                    window.location.reload();
                }
            })
            .catch(function () {
                errorBox.textContent = 'Gagal menyimpan follow up. Periksa koneksi lalu coba lagi.';
                errorBox.classList.remove('d-none');
            })
            .finally(function () {
                if (submitButton) {
                    submitButton.disabled = false;
                }
            });
    });
})();
</script>
@endonce
