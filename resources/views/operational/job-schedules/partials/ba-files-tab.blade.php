{{--
    Isi tab BA Files di halaman detail Job Schedule.

    Catatan klien #11 (Des 2026): baris BA Files per JOB (nomor job = satu kunjungan,
    semua ruangannya), bukan per ruangan. Satu area upload per nomor job; file disimpan
    di job_schedule yang sedang dibuka tanpa ruangan. File lama yang masih punya ruangan
    tetap tampil di bawah job-nya dengan nama ruangan sebagai info.

    Variabel: $jobSchedule, $baFiles (sudah digabung dari semua job_schedule bernomor job
    + type sama, lihat JobScheduleBaFile::jobScheduleIdsSharingBa()), $relatedJobScheduleRooms (opsional).
--}}
@php
    // Ruangan yang dicakup job ini (sama seperti tab Rental & Team) - hanya info.
    $baRooms = collect();
    if (isset($relatedJobScheduleRooms) && $relatedJobScheduleRooms->count() > 0) {
        $baRooms = $relatedJobScheduleRooms->map(function ($jsr) {
            $jaRoom = $jsr->jobAdviceRoom;
            $roomData = $jaRoom ? ($jaRoom->contractRoom?->room ?? $jaRoom->quotationRoom?->room ?? null) : null;

            return (object) [
                'id' => $roomData ? $roomData->id : ($jsr->room_id ?? $jsr->id),
                'room_name' => $roomData ? $roomData->room_name : ($jsr->room_name ?? 'Room'),
            ];
        })->unique('id');
    } elseif ($jobSchedule->room_id) {
        $baRooms = collect([(object) [
            'id' => $jobSchedule->room_id,
            'room_name' => $jobSchedule->room_name ?? ($jobSchedule->room->room_name ?? 'Main Room'),
        ]]);
    }

    // Kelompokkan per nomor job; job yang sedang dibuka selalu tampil pertama dengan
    // form upload walau belum ada file.
    $baFiles = $baFiles ?? collect();
    $baCurrentJobKey = (string) ($jobSchedule->job_number ?? '');
    $baFilesByJob = $baFiles->groupBy(function ($baFile) use ($baCurrentJobKey) {
        return (string) ($baFile->jobSchedule->job_number ?? $baCurrentJobKey);
    });

    $baJobGroups = collect([(object) [
        'job_number' => $baCurrentJobKey,
        'upload_job_schedule_id' => $jobSchedule->id,
        'files' => $baFilesByJob->get($baCurrentJobKey, collect()),
        'rooms' => $baRooms,
    ]]);
    foreach ($baFilesByJob as $baJobKey => $baJobFiles) {
        if ((string) $baJobKey === $baCurrentJobKey) {
            continue;
        }
        $baJobGroups->push((object) [
            'job_number' => (string) $baJobKey,
            'upload_job_schedule_id' => $baJobFiles->first()->job_schedule_id,
            'files' => $baJobFiles,
            'rooms' => collect(),
        ]);
    }

    $baUser = auth()->user();
    $canUpdateBA = $baUser && ($baUser->hasPermission('operational.job-schedules.update') || $baUser->hasPermission('operational.job-schedules.edit') || $baUser->hasPermission('operational.job-schedules.update.view'));
    $canApproveBA = $baUser && ($baUser->hasPermission('operational.job-schedules.approve-ba') ||
                   $baUser->hasPermission('operational.job-schedules.approve-ba.view') ||
                   $baUser->hasPermission('operational.job-schedules.approve'));
@endphp

@foreach($baJobGroups as $baJob)
<div class="ba-job-section mb-4" data-ba-job-number="{{ $baJob->job_number }}" style="border: 1px solid #dee2e6; border-radius: 8px; overflow: hidden;">
    <div class="ba-job-header" style="background-color: #f8f9fa; padding: 12px 16px; border-bottom: 1px solid #dee2e6; border-left: 5px solid #1e3a8a;">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div>
                <h6 class="mb-0" style="color: #495057;">
                    <i class="fas fa-briefcase me-2"></i>Job {{ $baJob->job_number !== '' ? $baJob->job_number : '(belum ada nomor job)' }}
                </h6>
                @if($baJob->rooms->count() > 0)
                <small class="text-muted">
                    <i class="fas fa-door-open me-1"></i>Ruangan: {{ $baJob->rooms->pluck('room_name')->filter()->unique()->implode(', ') }}
                </small>
                @endif
            </div>
            <form class="ba-upload-form d-flex gap-2" data-job-schedule-id="{{ $baJob->upload_job_schedule_id }}">
                @csrf
                <input type="file" name="file" class="form-control form-control-sm" style="max-width: 250px;" accept=".pdf,.jpg,.jpeg,.png,.doc,.docx">
                <button type="submit" class="btn btn-primary btn-sm">
                    <i class="fas fa-upload me-1"></i>Upload
                </button>
            </form>
        </div>
    </div>
    <div class="ba-job-files" style="padding: 16px;">
        @if($baJob->files->count() > 0)
        <table class="table table-sm table-bordered mb-0">
            <thead class="table-light">
                <tr>
                    <th style="width: 30%;">File Name</th>
                    <th style="width: 15%;">Size</th>
                    <th style="width: 15%;">Status</th>
                    <th style="width: 10%;">Needed for Invoice</th>
                    <th style="width: 10%;">Approved</th>
                    <th style="width: 15%;">Uploaded</th>
                    <th style="width: 15%;">Actions</th>
                </tr>
            </thead>
            <tbody>
                @foreach($baJob->files as $file)
                <tr data-file-id="{{ $file->id }}">
                    <td>
                        <i class="fas fa-file-pdf text-danger me-1"></i>
                        {{ Str::limit($file->file_name, 30) }}
                        @if(!empty($file->room_name))
                        <br><small class="text-muted"><i class="fas fa-door-open me-1"></i>Ruangan: {{ $file->room_name }}</small>
                        @endif
                    </td>
                    <td>{{ $file->formatted_file_size }}</td>
                    <td>
                        <span class="badge {{ $file->status_badge_class }}">
                            {{ $file->status_text }}
                        </span>
                    </td>
                    <td class="text-center">
                        <input type="checkbox" class="form-check-input ba-file-checkbox"
                               data-field="needed_for_invoice"
                               data-id="{{ $file->id }}"
                               {{ $file->needed_for_invoice ? 'checked' : '' }}
                               {{ $canUpdateBA ? '' : 'disabled' }}>
                    </td>
                    <td class="text-center">
                        @if($file->is_approved)
                            <span class="badge badge-success">
                                <i class="fas fa-check-circle me-1"></i>Approved
                            </span>
                        @else
                            <span class="text-muted small">Pending Approval</span>
                        @endif
                    </td>
                    <td>
                        {{ $file->uploaded_at ? $file->uploaded_at->format('d/M/Y H:i') : '-' }}<br>
                        <small class="text-muted">{{ $file->uploader->name ?? '-' }}</small>
                    </td>
                    <td>
                        <a href="{{ route('operational.job-schedules.ba-files.preview', $file->id) }}" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-outline-primary" title="Preview">
                            <i class="fas fa-eye"></i>
                        </a>
                        @if(!$file->is_approved && $canApproveBA)
                        <button type="button" class="btn btn-sm btn-success btn-approve-ba"
                                data-id="{{ $file->id }}" data-file-id="{{ $file->id }}" title="Approve BA File">
                            <i class="fas fa-check"></i>
                        </button>
                        @endif
                        <button type="button" class="btn btn-sm btn-danger btn-delete-ba"
                                data-id="{{ $file->id }}" data-file-id="{{ $file->id }}" title="Delete">
                            <i class="fas fa-trash"></i>
                        </button>
                    </td>
                </tr>
                @endforeach
            </tbody>
        </table>
        @else
        <p class="text-muted text-center mb-0">
            <i class="fas fa-info-circle me-1"></i>Belum ada BA File untuk job ini.
        </p>
        @endif
    </div>
</div>
@endforeach
