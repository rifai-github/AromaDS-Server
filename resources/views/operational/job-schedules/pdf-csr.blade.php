<!DOCTYPE html>
<html>
<head>
    <title>Customer Service Report</title>
    <style>
        @page { margin: 28px 34px 150px 34px; }
        body { font-family: sans-serif; font-size: 10px; color: #111; }
        .page-break { page-break-after: always; }

        .letterhead-table { width: 100%; margin-bottom: 46px; border-collapse: collapse; }
        .letterhead-table td { vertical-align: top; }
        .logo { width: 78px; }
        .company-name { font-size: 19px; font-weight: bold; text-align: right; }
        .document-title { font-size: 24px; font-weight: bold; text-align: center; margin: 8px 0 38px; letter-spacing: 0; }

        .info-wrap { width: 100%; border-collapse: collapse; margin-bottom: 28px; }
        .info-wrap td { vertical-align: top; }
        .left-info { width: 52%; padding-right: 24px; }
        .right-info { width: 48%; padding-left: 20px; }
        .section-label { font-size: 13px; margin-bottom: 8px; }
        .customer-name { font-size: 14px; font-weight: bold; margin-bottom: 6px; text-transform: uppercase; }
        .address-block { line-height: 1.25; margin-bottom: 24px; }
        .building-title { font-size: 13px; font-weight: bold; margin-bottom: 4px; text-transform: uppercase; }

        .meta-table { width: 100%; border-collapse: collapse; }
        .meta-table td { padding: 3px 0; vertical-align: top; font-size: 12px; }
        .meta-label { width: 122px; }
        .meta-separator { width: 12px; text-align: center; }

        .rooms-table { width: 100%; border-collapse: collapse; margin-top: 12px; font-size: 11px; }
        .rooms-table th {
            border: 1px solid #333;
            padding: 5px 6px;
            font-size: 13px;
            font-weight: bold;
            text-align: left;
            background: #fff;
            color: #111;
        }
        .rooms-table td { padding: 5px 6px; vertical-align: top; }
        .rooms-table .building-row td { padding-top: 8px; font-weight: bold; text-transform: uppercase; }
        .rooms-table .item-row td { border: 0; }

        .center { text-align: center; }
        .right { text-align: right; }

        .signature-table { width: 100%; margin-top: 195px; text-align: center; border-collapse: collapse; }
        .signature-table td { width: 50%; vertical-align: bottom; }
        .signature-line { width: 56%; border-top: 1px solid #555; margin: 54px auto 6px; }

        .header-qr { text-align: right; margin-top: 6px; }
        .header-qr img { width: 72px; height: 72px; }
        .footer-note {
            position: fixed;
            left: 0;
            right: 0;
            bottom: -42px;
            border-top: 2px solid #777;
            padding-top: 9px;
            text-align: center;
            color: #777;
            font-size: 10px;
            font-weight: bold;
        }
        .company-footer {
            position: fixed;
            left: 0;
            right: 0;
            bottom: -138px;
            border-top: 2px solid #777;
            padding-top: 6px;
            text-align: center;
            color: #777;
            font-size: 9px;
            line-height: 1.25;
        }
        .company-footer strong { color: #555; }

        .header-table { width: 100%; margin-bottom: 20px; border-bottom: 2px solid #214589; padding-bottom: 10px; display: none; }
        .header-table td { vertical-align: top; }
        .title { font-size: 20px; font-weight: bold; color: #214589; text-align: right; }
        .job-number { font-size: 14px; font-weight: bold; text-align: right; margin-top: 5px; }
        .info-table { width: 100%; margin-bottom: 20px; border-collapse: collapse; display: none; }
        .info-table td { padding: 5px; }
        .label { font-weight: bold; width: 120px; color: #555; }
        .footer { display: none; }
    </style>
</head>
<body>
    @foreach($groupedJobs as $jobNumber => $schedules)
        @php
            $company = \App\Models\Company::first();
            $mainJob = $schedules->first();
            $customerName = $mainJob->jobAdvice->customer->name ?? $mainJob->company_name ?? '-';
            $contractNo = $mainJob->jobAdvice->contract->contract_number ?? '-';

            // UAT 24 Nov 2026: Install Free (IF) dikenali dari tipe job ATAU nomor dokumen IF /
            // job advice Install Free - job IF bisa tersimpan bertipe 'install' dengan nomor IF.
            $mainTypeKey = strtolower(str_replace([' ', '-'], '_', (string) ($mainJob->type ?? '')));
            $jobAdviceTypeKey = strtolower(str_replace([' ', '-'], '_', (string) ($mainJob->jobAdvice->type ?? '')));
            $isInstallFreeReport = $mainTypeKey === 'install_free'
                || (in_array($mainTypeKey, ['install', 'installation'], true)
                    && (preg_match('#-IF/#i', (string) $jobNumber) || $jobAdviceTypeKey === 'install_free'));
            $isInstallReport = ! $isInstallFreeReport && in_array($mainTypeKey, ['install', 'installation'], true);
            // UAT 24 Nov 2026: header IF menyebut SQ No (Install Free tak punya kontrak), Install = Contract No.
            $headerRefLabel = $isInstallFreeReport ? 'SQ No' : 'Contract No';
            $headerRefValue = $isInstallFreeReport
                ? ($mainJob->quotation_number ?: ($mainJob->jobAdvice->quotation->quotation_number ?? '-'))
                : $contractNo;
            // UAT 24 Nov 2026: QTY = jumlah room bila SQ/kontrak berbasis room.
            // Basis harga kontrak menang atas basis SQ; kosong = 'rental'.
            $priceBasis = strtolower(trim((string) (
                trim((string) ($mainJob->jobAdvice->contract->price_basis ?? ''))
                    // Topan 17 Des 23.38 (MARS-CA/26-12/0010): JA dari kontrak tak punya SQ, basis ada di SQ kontrak.
                    ?: trim((string) ($mainJob->jobAdvice->contract->quotation->price_basis ?? ''))
                    ?: (trim((string) ($mainJob->jobAdvice->quotation->price_basis ?? '')) ?: 'rental')
            )));
            $rentalAliasOf = function ($jobAdviceRoom): ?string {
                $contractRental = $jobAdviceRoom?->contractRental ?? null;
                $quotationDetail = $jobAdviceRoom?->quotationDetail ?? null;
                $alias = trim((string) ($contractRental?->rental_alias ?? ''));
                if ($alias === '') {
                    $alias = trim((string) ($quotationDetail?->rental_alias ?? ''));
                }
                // Alias kontrak/SQ kosong (Habitat 9 Des 2026 15.19, MARS-CSR/26-12/0002): pakai
                // alias default master rental. printLabel tetap mencetak nama asli untuk basis rental.
                if ($alias === '') {
                    $alias = trim((string) ($jobAdviceRoom?->rentalProduct?->alias ?? ''));
                }

                return $alias !== '' ? $alias : null;
            };
            // Catatan klien #6 (Des 2026): semua cetakan job (IR, IF, CSR, Check, Remove, Change,
            // Complain) seragam dengan SQ — kolom Room dulu baru Rental; basis ruangan mencetak
            // rental alias, basis rental nama rental asli (MasterRental::printLabel). Nama
            // komponen/unit/kategori produk BOM tidak boleh tercetak sebagai pengganti rental.
            $rentalPrintLabelOf = function ($jobAdviceRoom) use ($rentalAliasOf, $priceBasis): string {
                $rental = $jobAdviceRoom?->rentalProduct ?? null;

                return \App\Models\MasterRental::printLabel(
                    $rentalAliasOf($jobAdviceRoom),
                    data_get($rental, 'rental_name') ?: data_get($jobAdviceRoom, 'rental_name'),
                    data_get($rental, 'rental_code'),
                    $priceBasis,
                );
            };

            // UAT 24 Nov 2026: kotak tanda tangan customer = PIC yang diinput di aplikasi beserta
            // tanda tangan verifikasinya, bukan nama perusahaan customer.
            $picReport = $schedules
                ->flatMap(fn ($sch) => $sch->jobReports ?? collect())
                ->filter(fn ($report) => filled($report->pic_name) || filled($report->signature_file) || filled($report->signature_data))
                ->sortByDesc(fn ($report) => $report->signature_at ?? $report->updated_at)
                ->first();
            $picName = trim((string) ($picReport?->pic_name ?? ''));
            $picSignatureSrc = null;
            if ($picReport && filled($picReport->signature_file) && is_file(public_path('uploads/' . ltrim($picReport->signature_file, '/')))) {
                $signaturePath = public_path('uploads/' . ltrim($picReport->signature_file, '/'));
                $picSignatureSrc = 'data:image/' . (pathinfo($signaturePath, PATHINFO_EXTENSION) ?: 'png') . ';base64,' . base64_encode(file_get_contents($signaturePath));
            } elseif ($picReport && str_starts_with((string) $picReport->signature_data, 'data:image')) {
                $picSignatureSrc = $picReport->signature_data;
            }

            // Collect all technicians and team names from all schedules in this group
            $technicians = collect();
            $teamNames = collect();
            $teamMemberNames = collect();
            foreach($schedules as $sch) {
                // If selective room printing, ONLY include technicians from schedules 
                // that actually contain the selected rooms.
                if ($selectedRoomIds) {
                    $hasTargetRoom = $sch->jobScheduleRooms->whereIn('id', $selectedRoomIds)->isNotEmpty();
                    if (!$hasTargetRoom) continue;
                }

                if ($sch->assignedTechnician) {
                    $technicians->push($sch->assignedTechnician->name);
                }
                foreach($sch->jobAssignSchedules as $assign) {
                    if ($assign->team) {
                        $teamNames->push($assign->team->team_name);
                        foreach (($assign->team->users ?? collect()) as $member) {
                            $teamMemberNames->push($member->name);
                        }
                    }
                }
            }
            $techName = $technicians->merge($teamNames)->unique()->filter()->implode(', ') ?: '-';
            // UAT 24 Nov 2026: kotak tanda tangan teknisi = nama petugas, bukan nama team.
            $technicianSignName = $technicians->unique()->filter()->implode(', ')
                ?: ($teamMemberNames->unique()->filter()->implode(', ') ?: $techName);

            $building = $mainJob->building;
            $buildingName = $building?->building_name
                ?? $mainJob->building_name
                ?? '-';

            $buildingAddressParts = collect([
                $building?->alamat_1 ?? $building?->address,
                data_get($building, 'alamat_2'),
                data_get($building, 'subdistrict.name'),
                data_get($building, 'district.name'),
                data_get($building, 'city.name'),
                data_get($building, 'province.name'),
                data_get($building, 'kode_pos') ?? data_get($building, 'postal_code'),
            ])->filter(fn ($part) => filled($part))->unique()->values();
            $address = $buildingAddressParts->isNotEmpty()
                ? $buildingAddressParts->implode(', ')
                : ($mainJob->building_name ?? '-');
            $companyName = $company->name ?? 'PT. PINK SERVICES INDONESIA';
            $companyAddress = trim((string) ($company->address ?? 'Komplek Kedoya Center Blok C 8-9 Jl. Raya Pejuangan No. 1 Kebon Jeruk. Jakarta 11530, Indonesia.'));
            $companyPhone = trim((string) ($company->phone ?? '+62 811-9350-083'));
            $companyWebsite = trim((string) ($company->website ?? 'www.adsscent.com'));
            $companyFooterLine = trim(collect([$companyAddress, $companyPhone ? 'Whatsapp: ' . $companyPhone : null, $companyWebsite])->filter()->implode('  '));
            
            // Use completed_at as the official report date, fallback to schedule_date
            $reportDate = $schedules->max('completed_at') ?? $mainJob->schedule_date;
            $dateFormatted = $reportDate ? \Carbon\Carbon::parse($reportDate)->format('d/M/Y') : '-';
            
            // Collect Rooms
            $rooms = collect();
            $formatJobType = function (?string $type): string {
                $normalized = strtolower(str_replace([' ', '-'], '_', (string) $type));

                return match (true) {
                    in_array($normalized, ['service', 'service_first', 'service_routine', 'csr', 'maintenance'], true) => 'Service/Refill',
                    $normalized === 'install_free' => 'Install Free',
                    in_array($normalized, ['install', 'installation'], true) => 'Install',
                    in_array($normalized, ['check', 'cek'], true) => 'Cek',
                    str_contains($normalized, 'complain') || str_contains($normalized, 'extra') => 'No Regular',
                    str_contains($normalized, 'remove') => 'Remove',
                    str_contains($normalized, 'change') => 'Change Rental',
                    default => $type ? ucwords(str_replace('_', ' ', $type)) : '-',
                };
            };
            $isServiceJobType = function (?string $type): bool {
                $normalized = strtolower(str_replace([' ', '-'], '_', (string) $type));

                return in_array($normalized, ['service', 'service_first', 'service_routine', 'csr', 'maintenance'], true);
            };
            $detectRentalMaterialComposition = function ($rental): array {
                $hasUnit = false;
                $hasNonUnit = false;

                foreach (($rental?->rentalDetails ?? collect()) as $detail) {
                    $category = $detail->productCategory ?? $detail->masterProduct?->productCategory;
                    $type = $detail->productType ?? $detail->masterProduct?->productType;
                    $isUnit = $category?->is_unit ?? $type?->is_unit;

                    if ($isUnit === null) {
                        continue;
                    }

                    if ((bool) $isUnit) {
                        $hasUnit = true;
                    } else {
                        $hasNonUnit = true;
                    }

                    if ($hasUnit && $hasNonUnit) {
                        break;
                    }
                }

                return ['has_unit' => $hasUnit, 'has_non_unit' => $hasNonUnit];
            };
            $resolveRentalFlowType = function ($jobAdviceRoom) use ($detectRentalMaterialComposition): ?string {
                $rental = $jobAdviceRoom?->rentalProduct;
                $rentalType = strtolower(trim(str_replace('-', '_', (string) ($rental?->rental_type ?? ''))));

                if (in_array($rentalType, ['unit_only', 'refill_only', 'unit_refill', 'rental_only'], true)) {
                    return $rentalType;
                }

                $composition = $detectRentalMaterialComposition($rental);

                if ($composition['has_unit'] && ! $composition['has_non_unit']) {
                    return 'unit_only';
                }

                if (! $composition['has_unit'] && $composition['has_non_unit']) {
                    return 'refill_only';
                }

                if ($composition['has_unit'] && $composition['has_non_unit']) {
                    return 'unit_refill';
                }

                return $rentalType ?: null;
            };
            $rentalBelongsToJob = function ($schedule, $jobAdviceRoom, bool $linkedThroughScheduleRoom = false) use ($resolveRentalFlowType): bool {
                if (! $jobAdviceRoom) {
                    return true;
                }

                $scheduleId = (int) ($schedule->id ?? 0);
                $jobType = strtolower(str_replace([' ', '-'], '_', (string) ($schedule->type ?? '')));
                $flowType = $resolveRentalFlowType($jobAdviceRoom);

                if (! $linkedThroughScheduleRoom) {
                    $linkedScheduleIds = collect([
                        (int) ($jobAdviceRoom->install_job_schedule_id ?? 0),
                        (int) ($jobAdviceRoom->service_job_schedule_id ?? 0),
                        (int) ($jobAdviceRoom->remove_job_schedule_id ?? 0),
                    ])->filter()->values();

                    if ($linkedScheduleIds->isNotEmpty()) {
                        return $linkedScheduleIds->contains($scheduleId);
                    }
                }

                if (! $flowType) {
                    return true;
                }

                return match (true) {
                    in_array($jobType, ['install', 'installation', 'install_free'], true) => in_array($flowType, ['unit_only', 'unit_refill', 'rental_only'], true),
                    in_array($jobType, ['check', 'cek'], true) => $flowType === 'unit_only',
                    in_array($jobType, ['service', 'service_first', 'service_routine', 'csr', 'maintenance'], true) => in_array($flowType, ['refill_only', 'unit_refill', 'rental_only'], true),
                    str_contains($jobType, 'remove') => in_array($flowType, ['unit_only', 'unit_refill', 'rental_only'], true),
                    default => true,
                };
            };
            $resolveRentalCategory = function ($jobAdviceRoom, ?string $jobType = null, $fallback = '-') use ($isServiceJobType): ?string {
                $rental = $jobAdviceRoom?->rentalProduct;
                $details = $rental?->rentalDetails ?? collect();

                $categories = $details
                    ->map(function ($detail) {
                        $category = $detail->masterProduct?->productCategory ?? $detail->productCategory;
                        $type = $detail->masterProduct?->productType ?? $detail->productType;

                        return [
                            'name' => $category?->name ?? $type?->name,
                            'is_unit' => (bool) ($category?->is_unit ?? $type?->is_unit ?? false),
                        ];
                    })
                    ->filter(fn ($category) => filled($category['name']))
                    ->unique('name')
                    ->values();

                $unitCategory = $categories->firstWhere('is_unit', true);
                $nonUnitCategory = $categories->firstWhere('is_unit', false);
                $firstCategory = $categories->first();

                if ($isServiceJobType($jobType)) {
                    $serviceCategory = $categories
                        ->where('is_unit', false)
                        ->first(function ($category) {
                            $name = strtolower((string) ($category['name'] ?? ''));

                            return str_contains($name, 'refill')
                                || str_contains($name, 'aroma')
                                || str_contains($name, 'scent')
                                || str_contains($name, 'fragrance');
                        });

                    if ($serviceCategory) {
                        return $serviceCategory['name'];
                    }

                    // A non-unit component (e.g. a replacement part/prefilter) is being
                    // serviced even when its category name doesn't literally say "refill".
                    // Presence of a unit category alongside it (unit_refill flow) does not
                    // mean there is nothing to print — only "no non-unit category at all"
                    // does, which is handled below.
                    if ($nonUnitCategory) {
                        return $nonUnitCategory['name'] ?: 'Refill';
                    }

                    $rentalText = strtolower(trim(collect([
                        data_get($rental, 'category'),
                        data_get($rental, 'rental_name'),
                        data_get($jobAdviceRoom, 'rental_name'),
                    ])->filter()->implode(' ')));

                    if (str_contains($rentalText, 'refill')
                        || str_contains($rentalText, 'aroma')
                        || str_contains($rentalText, 'scent')
                        || str_contains($rentalText, 'fragrance')) {
                        return 'Refill';
                    }

                    // Rental has known material composition (rentalDetails were resolved)
                    // and it's unit-only with no refill/part component - nothing to print.
                    if ($categories->isNotEmpty() && $unitCategory) {
                        return null;
                    }

                    // No composition data available at all - fall back to the rental's own
                    // name rather than silently dropping a legitimate service item.
                    return data_get($rental, 'category')
                        ?: (data_get($rental, 'rental_name')
                        ?: (data_get($jobAdviceRoom, 'rental_name') ?: $fallback));
                }

                $category = $unitCategory['name'] ?? $firstCategory['name'] ?? null;

                return $category
                    ?: (data_get($rental, 'category')
                    ?: (data_get($rental, 'rental_name')
                    ?: (data_get($jobAdviceRoom, 'rental_name') ?: $fallback)));
            };

            $printedRentalKeys = [];

            foreach($schedules as $sch) {
                // Determine Type Code
                $typeCode = 'S'; // Default Service
                $jobType = strtolower($sch->type ?? $mainJob->type ?? '');
                if (str_contains($jobType, 'rental') || str_contains($jobType, 'change')) {
                    $typeCode = 'R';
                } elseif (str_contains($jobType, 'complain')) {
                    $typeCode = 'C';
                }

                if($sch->jobScheduleRooms && $sch->jobScheduleRooms->count() > 0) {
                    foreach($sch->jobScheduleRooms as $roomPivot) {
                        // MOM-Fix: Filter selective printing if Room View
                        if ($selectedRoomIds && !in_array($roomPivot->id, $selectedRoomIds)) {
                            continue;
                        }

                        $rentalLinks = method_exists($roomPivot, 'relationLoaded')
                            ? ($roomPivot->relationLoaded('rentals') ? $roomPivot->rentals : collect())
                            : collect($roomPivot->rentals ?? []);
                        $jobAdviceRoomEntries = $rentalLinks->isNotEmpty()
                            ? $rentalLinks
                                ->map(fn ($link) => [
                                    'room' => $link->jobAdviceRoom,
                                    'linked_through_schedule_room' => true,
                                ])
                                ->filter(fn ($entry) => filled($entry['room']))
                                ->values()
                            : collect([[
                                'room' => $roomPivot->jobAdviceRoom,
                                'linked_through_schedule_room' => false,
                            ]])->filter(fn ($entry) => filled($entry['room']))->values();

                        foreach ($jobAdviceRoomEntries as $entry) {
                            $jobAdviceRoom = $entry['room'];

                            if (! $rentalBelongsToJob($sch, $jobAdviceRoom, $entry['linked_through_schedule_room'])) {
                                continue;
                            }

                            // Kategori BOM hanya dipakai untuk menyaring rental yang tak relevan
                            // (mis. rental unit-only di job service); yang dicetak selalu label rental.
                            if ($resolveRentalCategory($jobAdviceRoom, $sch->type ?? $mainJob->type ?? null) === null) {
                                continue;
                            }

                            $itemName = $rentalPrintLabelOf($jobAdviceRoom);

                            $roomName = $roomPivot->room->room_name ?? $roomPivot->room_name ?? 'Unknown Room';
                            $rentalKey = implode('|', [
                                $sch->id ?? $sch->job_number ?? $jobNumber,
                                $jobAdviceRoom?->id ?? 'no-advice-room',
                                $itemName,
                                $roomName,
                            ]);

                            if (isset($printedRentalKeys[$rentalKey])) {
                                continue;
                            }

                            $printedRentalKeys[$rentalKey] = true;

                            $rooms->push([
                                'reference' => $sch->job_number ?? $jobNumber,
                                'item' => $itemName,
                                // Berbasis room: satu baris = satu room. Berbasis rental: qty rental.
                                'qty' => $priceBasis === 'room' ? 1 : ($jobAdviceRoom?->quantity ?? 1),
                                'name' => $roomName,
                                'room_key' => $roomPivot->room_id ?? $roomPivot->id,
                                'type' => $isInstallFreeReport ? 'Install Free' : $formatJobType($sch->type ?? $mainJob->type ?? null),
                                'period' => $sch->period ?? '-'
                            ]);
                        }
                    }
                } elseif ($sch->room) {
                    $rooms->push([
                         'reference' => $sch->job_number ?? $jobNumber,
                         'item' => $sch->room->room_type ?? 'General Service',
                         'qty' => 1,
                         'name' => $sch->room->room_name,
                         'type' => $formatJobType($sch->type ?? $mainJob->type ?? null),
                         'period' => $sch->period ?? '-'
                    ]);
                } else {
                     $rooms->push([
                        'reference' => $sch->job_number ?? $jobNumber,
                        'item' => 'General Service',
                        'qty' => 1,
                        'name' => 'General Area',
                         'type' => $formatJobType($sch->type ?? $mainJob->type ?? null),
                         'period' => $sch->period ?? '-'
                    ]);
                }
            }
        @endphp

        @php
            // Dynamic Title Logic
            $jobTypeLower = strtolower($mainJob->type ?? '');
            
            // Default untuk CSR / Service
            $reportTitle = 'CUSTOMER SERVICE REPORT';
            
            if ($isInstallFreeReport) {
                // UAT 24 Nov 2026: judul mengikuti jenis job yang sebenarnya (IF vs IR).
                $reportTitle = 'INSTALL FREE REPORT';
            } elseif ($isInstallReport) {
                $reportTitle = 'INSTALLATION REPORT';
            } elseif ($jobTypeLower === 'check') {
                $reportTitle = 'CHECK REPORT';
            } elseif (str_contains($jobTypeLower, 'remove')) {
                $reportTitle = 'REMOVE REPORT';
            } elseif (!empty($jobTypeLower) && !in_array($jobTypeLower, ['service', 'service_first', 'service_routine', 'maintenance', 'complain', 'csr'])) {
                $reportTitle = strtoupper($mainJob->type) . ' REPORT';
            }

            // Pak Dicky 24 Des 2026: CSR tidak menampilkan rental (seperti Catalyst), jadi satu ruangan
            // dengan beberapa rental cukup satu baris. Cetakan IR/IF/Remove/dll tetap menampilkan rental.
            $showRental = $reportTitle !== 'CUSTOMER SERVICE REPORT';
            if (! $showRental) {
                $rooms = $rooms
                    ->groupBy(fn ($room) => implode('|', [$room['reference'], $room['room_key'] ?? $room['name'], $room['type'], $room['period']]))
                    ->map(fn ($rows) => array_merge($rows->first(), ['qty' => $rows->sum('qty')]))
                    ->values();
            }
        @endphp
        @php
            $logoPath = public_path('images/logo-blue.png');
            $logoSrc = $logoPath;
            if (file_exists($logoPath)) {
                $logoType = pathinfo($logoPath, PATHINFO_EXTENSION);
                $logoSrc = 'data:image/' . $logoType . ';base64,' . base64_encode(file_get_contents($logoPath));
            }
        @endphp

        <table class="letterhead-table">
            <tr>
                <td style="width: 34%;">
                    <img src="{{ $logoSrc }}" class="logo" alt="Logo">
                </td>
                <td style="width: 66%;">
                    <div class="company-name">{{ strtoupper($companyName) }}</div>
                    {{-- UAT 24 Nov 2026: QR nomor dokumen di bawah nama perusahaan. --}}
                    @php $reportQrSrc = \App\Support\PdfLetterhead::qrSrc($jobNumber ?: ($mainJob->job_number ?? null)); @endphp
                    @if ($reportQrSrc)
                        <div class="header-qr"><img src="{{ $reportQrSrc }}" alt="QR"></div>
                    @endif
                </td>
            </tr>
        </table>

        <div class="document-title">{{ $reportTitle }}</div>

        <table class="info-wrap">
            <tr>
                <td class="left-info">
                    <div class="section-label">Customer :</div>
                    <div class="customer-name">{{ $customerName }}</div>
                    <div class="address-block">{{ $mainJob->jobAdvice->customer->address ?? '-' }}</div>

                    <div class="section-label">Building :</div>
                    <div class="building-title">{{ $buildingName }}</div>
                    <div class="address-block">{{ $address }}</div>
                </td>
                <td class="right-info">
                    <table class="meta-table">
                        <tr>
                            <td class="meta-label">Job No</td>
                            <td class="meta-separator">:</td>
                            <td>{{ $jobNumber }}</td>
                        </tr>
                        <tr>
                            <td class="meta-label">{{ $headerRefLabel }}</td>
                            <td class="meta-separator">:</td>
                            <td>{{ $headerRefValue }}</td>
                        </tr>
                        <tr>
                            <td class="meta-label">Schedule Date</td>
                            <td class="meta-separator">:</td>
                            <td>{{ $dateFormatted }}</td>
                        </tr>
                        <tr>
                            <td class="meta-label">Technician</td>
                            <td class="meta-separator">:</td>
                            <td>{{ $techName }}</td>
                        </tr>
                    </table>
                </td>
            </tr>
        </table>

        <table class="rooms-table">
            <thead>
                <tr>
                    {{-- Catatan klien #6 (Des 2026): Room dulu, baru Rental (seragam dengan SQ). --}}
                    <th style="width: 18%;">Reference</th>
                    <th style="width: {{ $showRental ? 27 : ($priceBasis === 'room' ? 58 : 50) }}%;">Room</th>
                    {{-- AR 16 Des 2026: kolom Qty hanya untuk basis harga per rental. --}}
                    @if ($showRental)
                    <th style="width: {{ $priceBasis === 'room' ? 39 : 31 }}%;">Rental</th>
                    @endif
                    @if ($priceBasis !== 'room')
                    <th style="width: 8%;" class="center">Qty</th>
                    @endif
                    <th style="width: 8%;" class="center">Type</th>
                    <th style="width: 8%;" class="center">Period</th>
                </tr>
            </thead>
            <tbody>
                @foreach($rooms as $index => $room)
                <tr class="item-row">
                    <td>{{ $room['reference'] }}</td>
                    <td>{{ $room['name'] }}</td>
                    @if ($showRental)
                    <td>{{ $room['item'] }}</td>
                    @endif
                    @if ($priceBasis !== 'room')
                    <td class="center">{{ $room['qty'] }}</td>
                    @endif
                    <td class="center">{{ $room['type'] }}</td>
                    <td class="center">{{ $room['period'] }}</td>
                </tr>
                @endforeach
            </tbody>
        </table>

        {{-- QA 25 Nov 2026: kotak tanda tangan teknisi dihapus; cukup tanda tangan PIC beserta
             nama dan jabatannya. Nama teknisi tetap tercantum di baris "Technician" di atas. --}}
        @php $picPosition = trim((string) ($picReport?->pic_position ?? '')); @endphp
        <table class="signature-table">
            <tr>
                <td style="width: 100%;">
                    <p>Customer Signature</p>
                    @if ($picSignatureSrc)
                        <img src="{{ $picSignatureSrc }}" alt="Tanda tangan PIC" style="height: 50px; margin-bottom: -50px;">
                    @endif
                    <div class="signature-line" style="width: 28%;"></div>
                    <p>{{ $picName !== '' ? $picName : '(PIC)' }}</p>
                    @if ($picPosition !== '')
                        <p style="margin-top: -6px;">{{ $picPosition }}</p>
                    @endif
                </td>
            </tr>
        </table>

        <div class="footer-note">
            This Job Report was generated on {{ date('d/M/Y - H:i:s') }} and is valid without the signature and seal.
        </div>

        <div class="company-footer">
            @include('pdf.partials.identity-footer')
        </div>

        @if(!$loop->last)
            <div class="page-break"></div>
        @endif
    @endforeach
</body>
</html>
