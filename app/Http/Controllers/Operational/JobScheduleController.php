<?php

namespace App\Http\Controllers\Operational;

use App\Http\Controllers\Controller;
use App\Http\Traits\AccessControlFilterTrait;
use App\Models\JobSchedule;
use App\Models\JobAssignment;
use App\Models\JobMaterial;
use App\Models\JobMaterialTransfer;
use App\Services\DocumentNumberService;
use App\Models\PeriodicJob;
use App\Models\Team;
use App\Models\MasterProduct;
use App\Models\Company;
use App\Models\Contract;
use App\Models\Building;
use App\Models\Branch;
use App\Models\OperationalArea;
use App\Models\User;
use App\Models\Quotation;
use App\Models\Warehouse;
use App\Models\WarehouseProduct;
use App\Models\InventoryMovement;
use App\Models\UnitOnWall;
use App\Models\UnitOnWallHistory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use App\Services\OperationalAreaService;

class JobScheduleController extends Controller
{
    use AccessControlFilterTrait;
    use \App\Http\Traits\ColumnFilterTrait;

    private function extractRentalModelTokens(?string $value): array
    {
        if (!$value) {
            return [];
        }

        preg_match_all('/[A-Z]+\s*-?\d+[A-Z0-9-]*/i', strtoupper($value), $matches);

        return collect($matches[0] ?? [])
            ->map(fn ($token) => preg_replace('/[^A-Z0-9]/', '', $token))
            ->filter(fn ($token) => preg_match('/[A-Z]/', $token) && preg_match('/\d/', $token))
            ->unique()
            ->values()
            ->all();
    }

    protected function resolvePreferredRentalDetailProduct($detail, $rental, $fallbackProduct = null)
    {
        // Klien 6 Des 2026: produk yang diijinkan lewat resolver tunggal (kosong = semua Material List).
        $selectedProducts = $detail->effectiveAllowedProducts();

        if ($selectedProducts->isEmpty()) {
            return $fallbackProduct;
        }

        $tokens = array_values(array_unique(array_merge(
            $this->extractRentalModelTokens($rental->rental_name ?? null),
            $this->extractRentalModelTokens($rental->rental_code ?? null)
        )));

        $scoredCandidates = $selectedProducts->map(function ($candidate) use ($tokens, $detail, $fallbackProduct) {
            $haystack = strtoupper(implode(' ', array_filter([
                $candidate->name ?? null,
                $candidate->sku ?? null,
                $candidate->variant_name ?? null,
            ])));
            $normalizedHaystack = preg_replace('/[^A-Z0-9]/', '', $haystack);

            $score = 0;
            foreach ($tokens as $token) {
                if ($token && str_contains($normalizedHaystack, $token)) {
                    $score += 100;
                }
            }

            if ($fallbackProduct && $candidate->id === $fallbackProduct->id) {
                $score += 25;
            }

            if ($detail->product_type_id && $candidate->product_type_id === $detail->product_type_id) {
                $score += 10;
            }

            if ($detail->product_category_id && $candidate->product_category_id === $detail->product_category_id) {
                $score += 5;
            }

            return [
                'product' => $candidate,
                'score' => $score,
                'sort_order' => $candidate->pivot->sort_order ?? 9999,
            ];
        })->sortBy([
            ['score', 'desc'],
            ['sort_order', 'asc'],
        ])->values();

        $bestCandidate = $scoredCandidates->first();
        if (!$bestCandidate) {
            return $fallbackProduct;
        }

        if (($bestCandidate['score'] ?? 0) > 0) {
            return $bestCandidate['product'];
        }

        if ($fallbackProduct && $selectedProducts->contains('id', $fallbackProduct->id)) {
            return $fallbackProduct;
        }

        return $selectedProducts->sortBy(fn ($product) => $product->pivot->sort_order ?? 9999)->first();
    }
    
    public function index(Request $request)
    {
        $viewMode = $request->get('view_mode', 'job');

        // QA 25 Nov 2026: "Back to List" dari detail job harus kembali ke daftar dengan filter
        // terakhir. Filter daftar hidup di query string; simpan per sesi tiap halaman daftar dibuka.
        if ($request->hasSession() && ! $request->ajax() && ! $request->wantsJson()) {
            $request->session()->put('job_schedules.list_query', $request->query());
        }

        if ($viewMode === 'room') {
            $query = \App\Models\JobScheduleRoom::with([
                'jobSchedule.jobAdvice.customer',
                'jobSchedule.jobAdvice.quotation',
                'jobSchedule.jobAdvice.contract.quotation.branch.city',
                'jobSchedule.building.city',
                'jobSchedule.building.branch.city',
                'jobSchedule.building.district',
                'jobSchedule.assignedTechnician',
                'jobSchedule.createdBy',
                'jobSchedule.updatedBy',
                'jobSchedule.jobAssignSchedules.team',
                'jobSchedule.jobAssignSchedules.jobAssignMaterialIssues.materialIssue.items',
                'jobSchedule.jobScheduleRooms', // Added for granular status logic
                'room',
                'roomAssignment.team'
            ]);
        } else {
            $query = JobSchedule::with([
                'jobAdvice.customer',
                'jobAdvice.quotation',
                'jobAdvice.contract.quotation.branch.city',
                'building.city',
                'building.branch.city',
                'building.district',
                'room',
                'assignedTechnician',
                'createdBy',
                'updatedBy',
                'jobAssignSchedules.team',
                'jobAssignSchedules.jobAssignMaterialIssues.materialIssue.items',
                'jobScheduleRooms'
            ]);

            // Fix Duplication in Job View:
            // Show one representative per generated visit. Once Material Assign has created
            // a job_number, keep each job_number separated so old/new material batches do
            // not share rooms or status badges in the dashboard.
            // QA batch 4 + klien 28 Nov 2026: job service dikelompokkan per KUNJUNGAN (jarak hari dari
            // service pertama), bukan nomor periode — seri rental 2-bulanan & bulanan yang jatuh di
            // bulan yang sama jadi satu baris. Harus sama dengan JobSchedule::serviceVisitKey().
            [$visitPeriodSql, $visitOffsetSql] = \App\Models\JobSchedule::serviceVisitGroupingSql(
                \Illuminate\Support\Facades\Schema::hasColumn((new \App\Models\JobSchedule)->getTable(), 'service_interval_days')
            );
            $query->where(function ($q) use ($visitPeriodSql, $visitOffsetSql) {
                $table = (new \App\Models\JobSchedule)->getTable();
                $q->whereIn('id', function ($sub) use ($table, $visitPeriodSql, $visitOffsetSql) {
                    $sub->selectRaw('MIN(id)')
                        ->from($table)
                        ->whereNotNull('job_advice_id')
                        ->whereNull('deleted_at')
                        ->groupBy('job_advice_id', 'building_id', 'type', 'job_number')
                        ->groupByRaw($visitPeriodSql)
                        ->groupByRaw($visitOffsetSql)
                        // QA 26 Nov 2026: Job Check Unit Only (material_checked sejak dibuat) jangan
                        // digabung dengan CSR ruangan lain di periode yang sama selama belum bernomor.
                        // Harus sama dengan unassignedServiceFlowMarker().
                        ->groupByRaw("CASE WHEN (job_number IS NULL OR job_number = '') AND LOWER(COALESCE(type, '')) IN ('service', 'service_first', 'service_routine') AND COALESCE(material_checked, 0) = 1 THEN 1 ELSE 0 END");
                })
                ->orWhereNull('job_advice_id');
            });
        }

        // Apply access control filter
        $user = Auth::user();
        // Tim 8 Des 2026 (Mantaria): Hirarki Data "Company" = semua data, sama seperti Management.
        $hasCompanyAccess = $user->accessLevels()->where('access_type', 'company')->where('is_active', true)->exists();
        if (!$user->hasManagementBypassRole() && !$hasCompanyAccess) {
            $accessibleUserIds = $this->getAccessibleUserIds($user);
            
            // Get teams where user is leader or member
            $userTeamIds = \DB::table('teams')
                ->where('team_head_id', $user->id)
                ->pluck('id')
                ->merge(
                    \DB::table('team_members')
                        ->where('user_id', $user->id)
                        ->pluck('team_id')
                )
                ->unique()
                ->toArray();
            
            // Get allowed branch IDs from Hierarchy Data
            $branchIds = [];
            $branchAccess = $user->accessLevels()
                ->where('access_type', 'branch')
                ->where('is_active', true)
                ->first();
            if ($branchAccess) {
                $config = $branchAccess->access_config ?? [];
                $branchIds = $config['allowed_branches'] ?? [];
                if (empty($branchIds) && $user->branch_id) {
                    $branchIds = [$user->branch_id];
                }
            }
            $branchIds = collect($branchIds)->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
            $branchCityIds = empty($branchIds)
                ? []
                : Branch::whereIn('id', $branchIds)->pluck('city_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
            $operationalAreaCityIds = empty($branchIds)
                ? []
                : OperationalArea::whereIn('branch_id', $branchIds)
                    ->where('is_active', true)
                    ->whereNull('delete_at')
                    ->pluck('city_id')
                    ->filter()
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values()
                    ->all();
            $branchCityIds = collect($branchCityIds)
                ->merge($operationalAreaCityIds)
                ->unique()
                ->values()
                ->all();
            
            // Keputusan klien 26 Nov 2026: Hirarki Data Cabang adalah BATAS. User ber-Hirarki Cabang
            // hanya melihat job yang gedungnya di cabang (atau area kota) yang dipilih, plus job yang
            // ditugaskan ke timnya. Tanpa Hirarki Cabang: perilaku lama (data sendiri/bawahan/JA,
            // tim).
            $branchHasColumn = \Schema::hasColumn('buildings', 'branch_id');
            // Tim 30 Nov 2026: gedung yang branch-nya diatur manual hanya ikut branch itu (bukan kota).
            $inAllowedBranch = function ($buildingQ) use ($branchIds, $branchCityIds, $branchHasColumn) {
                $buildingQ->where(function ($branchQ) use ($branchIds, $branchCityIds, $branchHasColumn) {
                    if (!empty($branchIds) && $branchHasColumn) {
                        $branchQ->whereIn('branch_id', $branchIds);
                    }

                    if (!empty($branchCityIds)) {
                        $branchQ->orWhere(function ($cityQ) use ($branchCityIds, $branchHasColumn) {
                            if ($branchHasColumn) {
                                $cityQ->whereNull('branch_id');
                            }
                            $cityQ->whereIn('city_id', $branchCityIds);
                        });
                    }
                });
            };
            // Job yang sudah bernomor tetap milik branch di nomornya (mis. JKT-CSR/...), walau branch
            // gedungnya kemudian diganti: hanya job berikutnya yang pindah (jawaban tim 1 Des 2026).
            $allowedBranchCodes = empty($branchIds)
                ? []
                : Branch::whereIn('id', $branchIds)->pluck('code')->filter()->map(fn ($code) => strtoupper(trim($code)))->unique()->values()->all();
            // Hirarki + Cabang di-set bersamaan: job dari JA bawahan ikut terlihat (Pak Hengky 17 Des 2026).
            $teamUserIds = empty($branchIds) ? [] : $this->explicitTeamUserIds($user);
            $jobAccess = function ($q) use ($teamUserIds, $accessibleUserIds, $userTeamIds, $branchIds, $branchCityIds, $inAllowedBranch, $allowedBranchCodes) {
                if (!empty($branchIds) || !empty($branchCityIds)) {
                    $q->where(function ($branchJobQ) use ($inAllowedBranch, $allowedBranchCodes) {
                        $branchJobQ->where(function ($unnumberedQ) use ($inAllowedBranch) {
                            $unnumberedQ->where(fn ($n) => $n->whereNull('job_number')->orWhere('job_number', ''))
                                ->whereHas('building', $inAllowedBranch);
                        });
                        if (!empty($allowedBranchCodes)) {
                            $branchJobQ->orWhere(function ($numberedQ) use ($allowedBranchCodes) {
                                foreach ($allowedBranchCodes as $code) {
                                    $numberedQ->orWhere('job_number', 'like', $code.'-%');
                                }
                            });
                        } else {
                            $branchJobQ->orWhere(function ($numberedQ) use ($inAllowedBranch) {
                                $numberedQ->whereNotNull('job_number')->where('job_number', '!=', '')
                                    ->whereHas('building', $inAllowedBranch);
                            });
                        }
                    })
                      ->orWhereHas('jobAssignSchedules', function ($assignQ) use ($userTeamIds) {
                          $assignQ->whereIn('team_id', $userTeamIds);
                      });

                    if (!empty($teamUserIds)) {
                        $q->orWhereHas('jobAdvice', fn ($adviceQ) => $adviceQ->where(fn ($ownerQ) => $ownerQ
                            ->whereIn('created_by', $teamUserIds)
                            ->orWhereIn('request_by', $teamUserIds)));
                    }

                    return;
                }

                $q->whereIn('created_by', $accessibleUserIds)
                  ->orWhereHas('jobAdvice', function ($adviceQ) use ($accessibleUserIds) {
                      $adviceQ->whereIn('created_by', $accessibleUserIds)
                              ->orWhereIn('request_by', $accessibleUserIds);
                  })
                  ->orWhereHas('jobAssignSchedules', function ($assignQ) use ($userTeamIds) {
                      $assignQ->whereIn('team_id', $userTeamIds);
                  });
            };

            if ($viewMode === 'room') {
                $query->whereHas('jobSchedule', function ($q) use ($jobAccess) {
                    $q->where($jobAccess);
                });
            } else {
                $query->where($jobAccess);
            }
        }
        
        // Apply filters
        // Common filters mapping to appropriate relations
        $applyJobFilter = function($q, $column, $operator, $value) use ($viewMode) {
            if ($viewMode === 'room') {
                $q->whereHas('jobSchedule', function($jq) use ($column, $operator, $value) {
                    $jq->where($column, $operator, $value);
                });
            } else {
                $q->where($column, $operator, $value);
            }
        };

        if ($request->filled('search') && !$request->has('filter')) {
            $search = $request->search;
            if ($viewMode === 'room') {
                $query->where(function($masterQ) use ($search) {
                     $masterQ->whereHas('jobSchedule', function($q) use ($search) {
                         $q->where('job_number', 'like', "%{$search}%")
                           ->orWhere('company_name', 'like', "%{$search}%")
                           ->orWhere('contract_number', 'like', "%{$search}%")
                           ->orWhere('quotation_number', 'like', "%{$search}%")
                           ->orWhereHas('jobAdvice.quotation', function($subQ) use ($search) {
                               $subQ->where('quotation_number', 'like', "%{$search}%");
                           })
                           ->orWhereHas('jobAdvice.customer', function($subQ) use ($search) {
                               $subQ->where('name', 'like', "%{$search}%");
                           })
                           ->orWhereHas('building', function($subQ) use ($search) {
                               $subQ->where('nama_gedung', 'like', "%{$search}%");
                           });
                     })->orWhereHas('room', function($rQ) use ($search) {
                        $rQ->where('room_name', 'like', "%{$search}%");
                     });
                });
            } else {
                $query->where(function($q) use ($search) {
                    $q->where('job_number', 'like', "%{$search}%")
                      ->orWhere('company_name', 'like', "%{$search}%")
                      ->orWhere('contract_number', 'like', "%{$search}%")
                      ->orWhere('quotation_number', 'like', "%{$search}%")
                      ->orWhereHas('jobAdvice.quotation', function($subQ) use ($search) {
                          $subQ->where('quotation_number', 'like', "%{$search}%");
                      })
                      ->orWhereHas('jobAdvice.customer', function($subQ) use ($search) {
                          $subQ->where('name', 'like', "%{$search}%");
                      })
                      ->orWhereHas('building', function($subQ) use ($search) {
                          $subQ->where('nama_gedung', 'like', "%{$search}%");
                      });
                });
            }
        }

        if ($request->filled('type') && !$request->has('filter')) {
            $applyJobFilter($query, 'type', '=', $request->type);
        }

        if ($request->filled('status') && !$request->has('filter')) {
            if ($viewMode === 'room') {
                $query->whereHas('jobSchedule', function($q) use ($request) {
                     $q->where('status', $request->status);
                });
            } else {
                $query->where('status', $request->status);
            }
        }

        if ($request->filled('building_id') && !$request->has('filter')) {
             $applyJobFilter($query, 'building_id', '=', $request->building_id);
        }

        if ($request->filled('contract_number') && !$request->has('filter')) {
             $this->applyDisplayContractNumberFilter($query, $request->contract_number, $viewMode);
        }
        
        if ($request->filled('schedule_date') && !$request->has('filter')) {
             $applyJobFilter($query, 'schedule_date', '=', $request->schedule_date);
        }

        if ($request->filled('company_name') && !$request->has('filter')) {
             if ($viewMode === 'room') {
                 $query->whereHas('jobSchedule', function($q) use ($request) {
                     $q->where('company_name', 'like', "%{$request->company_name}%")
                       ->orWhereHas('jobAdvice.customer', function($subQ) use ($request) {
                           $subQ->where('name', 'like', "%{$request->company_name}%");
                       });
                 });
             } else {
                 $query->where(function($q) use ($request) {
                    $q->where('company_name', 'like', "%{$request->company_name}%")
                      ->orWhereHas('jobAdvice.customer', function($subQ) use ($request) {
                          $subQ->where('name', 'like', "%{$request->company_name}%");
                      });
                });
             }
        }

        if ($request->filled('date_from')) {
            if ($viewMode === 'room') {
                 $query->whereHas('jobSchedule', function($jq) use ($request) {
                     $jq->whereDate('schedule_date', '>=', $request->date_from);
                 });
            } else {
                 $query->whereDate('schedule_date', '>=', $request->date_from);
            }
        }

        if ($request->filled('date_to')) {
            if ($viewMode === 'room') {
                 $query->whereHas('jobSchedule', function($jq) use ($request) {
                     $jq->whereDate('schedule_date', '<=', $request->date_to);
                 });
            } else {
                 $query->whereDate('schedule_date', '<=', $request->date_to);
             }
        }
        
        // Generic Column Filter
        if ($request->has('filter')) {
            foreach ($request->input('filter') as $key => $value) {
                if ($value === null || $value === '') continue;
                
                // Special handling for building relation filters
                $normalizedKey = str_replace('__', '.', $key);
                if ($normalizedKey === 'building.nama_gedung' || $key === 'building__nama_gedung') {
                    if ($viewMode === 'room') {
                        $query->whereHas('jobSchedule.building', function($q) use ($value) {
                            $q->where('nama_gedung', 'like', "%{$value}%");
                        });
                    } else {
                        $query->whereHas('building', function($q) use ($value) {
                            $q->where('nama_gedung', 'like', "%{$value}%");
                        });
                    }
                    continue; 
                }

                // Branch Service resolves the job building city to the registered service branch.
                if (in_array($normalizedKey, ['building.city.name', 'building.district.name'], true) || in_array($key, ['building__city__name', 'building__district__name'], true)) {
                    if ($viewMode === 'room') {
                        $query->where(function($q) use ($value) {
                            $q->whereHas('jobSchedule.building', function($buildingQ) use ($value) {
                                $buildingQ->whereHas('city.branches', function($branchQ) use ($value) {
                                    $branchQ->where('is_active', true)
                                        ->where(function ($branchSearchQ) use ($value) {
                                            $branchSearchQ->where('code', 'like', "%{$value}%")
                                                ->orWhere('name', 'like', "%{$value}%");
                                        });
                                })
                                ->orWhereIn('city_id', OperationalArea::query()
                                    ->select('city_id')
                                    ->where('is_active', true)
                                    ->whereNull('delete_at')
                                    ->whereHas('branch', function ($branchQ) use ($value) {
                                        $branchQ->where('is_active', true)
                                            ->where(function ($branchSearchQ) use ($value) {
                                                $branchSearchQ->where('code', 'like', "%{$value}%")
                                                    ->orWhere('name', 'like', "%{$value}%");
                                            });
                                    }))
                                ->orWhereHas('branch', function($branchQ) use ($value) {
                                    $branchQ->where('name', 'like', "%{$value}%")
                                        ->orWhere('code', 'like', "%{$value}%");
                                })
                                ->orWhereHas('city', function($cityQ) use ($value) {
                                    $cityQ->where('name', 'like', "%{$value}%");
                                })
                                ->orWhereHas('district', function($districtQ) use ($value) {
                                    $districtQ->where('name', 'like', "%{$value}%");
                                });
                            })
                            ->orWhereHas('jobSchedule', function($jobQ) use ($value) {
                                $jobQ->where('district', 'like', "%{$value}%");
                            });
                        });
                    } else {
                        $query->where(function($q) use ($value) {
                            $q->whereHas('building', function($buildingQ) use ($value) {
                                $buildingQ->whereHas('city.branches', function($branchQ) use ($value) {
                                    $branchQ->where('is_active', true)
                                        ->where(function ($branchSearchQ) use ($value) {
                                            $branchSearchQ->where('code', 'like', "%{$value}%")
                                                ->orWhere('name', 'like', "%{$value}%");
                                        });
                                })
                                ->orWhereIn('city_id', OperationalArea::query()
                                    ->select('city_id')
                                    ->where('is_active', true)
                                    ->whereNull('delete_at')
                                    ->whereHas('branch', function ($branchQ) use ($value) {
                                        $branchQ->where('is_active', true)
                                            ->where(function ($branchSearchQ) use ($value) {
                                                $branchSearchQ->where('code', 'like', "%{$value}%")
                                                    ->orWhere('name', 'like', "%{$value}%");
                                            });
                                    }))
                                ->orWhereHas('branch', function($branchQ) use ($value) {
                                    $branchQ->where('name', 'like', "%{$value}%")
                                        ->orWhere('code', 'like', "%{$value}%");
                                })
                                ->orWhereHas('city', function($cityQ) use ($value) {
                                    $cityQ->where('name', 'like', "%{$value}%");
                                })
                                ->orWhereHas('district', function($districtQ) use ($value) {
                                    $districtQ->where('name', 'like', "%{$value}%");
                                });
                            })
                            ->orWhere('district', 'like', "%{$value}%");
                        });
                    }
                    continue;
                }
                if ($normalizedKey === 'status') {
                    // Dropdown mengirim kode status -> dicocokkan persis (JobSchedule::scopeStatusColumnFilter);
                    // teks bebas dari pemanggil lain tetap memakai pencocokan LIKE lama.
                    // Room View: filter pada status job induk.
                    if ($viewMode === 'room') {
                        $query->whereHas('jobSchedule', function($jq) use ($value) {
                            $jq->statusColumnFilter((string) $value);
                        });
                    } else {
                        $query->statusColumnFilter((string) $value);
                    }
                    continue;
                }

                if ($normalizedKey === 'contract_number') {
                    $this->applyDisplayContractNumberFilter($query, $value, $viewMode);
                    continue;
                }

                if ($normalizedKey === 'issue_date') {
                    $query->where(
                        JobSchedule::issuedAtQuery()->whereColumn('job_assign_schedules.job_schedule_id', $viewMode === 'room' ? 'job_schedule_rooms.job_schedule_id' : 'job_schedules.id'),
                        'like',
                        "%{$value}%"
                    );
                    continue;
                }

                // Hengky 12 Des 2026 (MARS-RV/26-11/0001): kolom Reference menampilkan nomor JA,
                // tapi filternya hanya membaca job_schedules.reference_number yang kosong untuk
                // job Remove. Cocokkan ke sumber yang sama dengan tampilan.
                if ($normalizedKey === 'reference_number') {
                    $referenceFilter = function ($jobQ) use ($value) {
                        $jobQ->where(function ($q) use ($value) {
                            $q->whereHas('jobAdvice', fn ($ja) => $ja->where('job_advice_number', 'like', "%{$value}%"))
                                ->orWhere('reference_number', 'like', "%{$value}%")
                                ->orWhere('job_reference_number', 'like', "%{$value}%");
                        });
                    };
                    $viewMode === 'room' ? $query->whereHas('jobSchedule', $referenceFilter) : $referenceFilter($query);
                    continue;
                }
                
                // Adjust key for Room View
                $targetKey = $normalizedKey;
                if ($viewMode === 'room') {
                    $jobColumns = [
                        'job_number', 'type', 'company_name', 'contract_number', 'period',
                        'schedule_date', 'expected_date', 'ba_date',
                        'assign_date', 'postal_code', 'district',
                        'internal_notes', 'reference_number'
                    ];
                    if (in_array($key, $jobColumns)) {
                        $targetKey = 'jobSchedule.' . $key;
                    } elseif (str_starts_with($normalizedKey, 'building.')) {
                        $targetKey = 'jobSchedule.' . $normalizedKey;
                    } elseif (str_starts_with($normalizedKey, 'jobAssignSchedules.')) {
                        $targetKey = 'jobSchedule.' . $normalizedKey;
                    }
                }
                
                $allowedDirectColumns = [
                    'job_number', 'type', 'company_name', 'contract_number', 'period',
                    'schedule_date', 'expected_date', 'ba_date',
                    'assign_date', 'postal_code', 'district',
                    'internal_notes', 'reference_number', 'status', 'day', 'sub_district'
                ];
                
                if (str_contains($targetKey, '.')) {
                    $parts = explode('.', $targetKey);
                    $column = array_pop($parts);
                    $relation = implode('.', $parts);
                    $query->whereHas($relation, function($q) use ($column, $value) {
                        $q->where($column, 'like', "%{$value}%");
                    });
                } else {
                    if (in_array($targetKey, $allowedDirectColumns)) {
                        $query->where($targetKey, 'like', "%{$value}%");
                    }
                }
            }
        }

        // Hengky 12 Des 2026: header kolom bisa diklik (script global di layout mengirim
        // sort/direction), tapi daftar ini dulu tidak pernah membacanya. Urutan bawaan di
        // bawah tetap dipakai sebagai pemecah seri.
        $sortableColumns = [
            'job_number', 'type', 'reference_number', 'status', 'company_name', 'contract_number',
            'schedule_date', 'expected_date', 'ba_date', 'assign_date', 'issue_date',
            'postal_code', 'district', 'internal_notes', 'created_at', 'updated_at',
        ];
        $sortColumn = $request->get('sort');
        if (in_array($sortColumn, $sortableColumns, true)) {
            $sortDirection = strtolower((string) $request->get('direction')) === 'desc' ? 'desc' : 'asc';
            if ($sortColumn === 'issue_date') {
                $query->orderBy(
                    JobSchedule::issuedAtQuery()->whereColumn('job_assign_schedules.job_schedule_id', $viewMode === 'room' ? 'job_schedule_rooms.job_schedule_id' : 'job_schedules.id'),
                    $sortDirection
                );
            } elseif ($viewMode === 'room') {
                $query->orderBy(
                    JobSchedule::select($sortColumn)->whereColumn('job_schedules.id', 'job_schedule_rooms.job_schedule_id')->limit(1),
                    $sortDirection
                );
            } else {
                $query->orderBy('job_schedules.' . $sortColumn, $sortDirection);
            }
        }

        // Handling Sort for Room View (if sorting by Job properties)
        if ($viewMode === 'room') {
             $query->orderBy('created_at', 'desc');
        } else {
             // QA batch 4 (27 Nov 2026): baris yang dibuat sekaligus (seri service beberapa rental)
             // diurutkan per tanggal jadwal, supaya bulan yang sama berdampingan.
             $query->with(['jobAssignSchedules.team'])
                ->orderBy('created_at', 'desc')
                ->orderBy('schedule_date')
                ->orderBy('id');
        }
        
        $jobSchedules = $query->paginateStd(25);

        // Fix for Fragmented Data: aggregate rooms from sibling JobSchedules
        // with a single batched lookup per page to avoid N+1 queries.
        if ($viewMode !== 'room') {
            $this->attachGroupedRoomsToJobs($jobSchedules);
        }

        $issuedAtByJob = JobSchedule::issuedAtQuery()
            ->selectRaw('job_assign_schedules.job_schedule_id')
            ->whereIn('job_assign_schedules.job_schedule_id', $jobSchedules->pluck($viewMode === 'room' ? 'job_schedule_id' : 'id'))
            ->groupBy('job_assign_schedules.job_schedule_id')
            ->pluck('issued_at', 'job_schedule_id');

        if ($request->ajax() || $request->wantsJson()) {
            return response()->json([
                'status' => 'success',
                'data' => $jobSchedules->items()
            ]);
        }

        [
            $technicians,
            $teams,
        ] = $this->getIndexFilterOptions();

        // Check permissions for dropdown actions
        $canUseJobScheduleActions = $this->canUseJobScheduleActions($user);
        $canSuspend = $canUseJobScheduleActions || $user->hasPermission('operational.job-schedules-suspend.update');
        $canDPF = $canUseJobScheduleActions || $user->hasPermission('operational.job-schedules-dpf.update');
        $canUnpostBA = $canUseJobScheduleActions || $user->hasPermission('operational.job-schedules-unpost-ba.update');
        $canUnpostIssue = $canUseJobScheduleActions || $user->hasPermission('operational.job-schedules-unpost-issue.update');
        $canUnassignTeam = $canUseJobScheduleActions || $user->hasPermission('operational.job-schedules-unassign-team.update');
        $canMaterialAssign = $canUseJobScheduleActions || $user->hasPermission('operational.job-schedules-material-assign.update');
        $canUnassignMaterial = $canUseJobScheduleActions || $user->hasPermission('operational.job-schedules-unassign-material.update');
        $canPrint = $user->hasPermission('operational.job-schedules-print.print')
            || $user->hasPermission('operational.job-schedules-print.view');
        $canAssignTeam = $canUseJobScheduleActions || $user->hasPermission('operational.job-schedules-assign-team.update');

        // UAT 24 Nov 2026: badge SUSPEND per job. Hanya job di kontrak yang punya suspensi
        // room terbuka yang dihitung, supaya halaman daftar tidak menambah query per baris.
        $suspensionBadges = $this->suspensionBadgesFor(collect($jobSchedules->items()));

        // Tim 3 Des 2026: badge HOLD Ganti Rental.
        $changeRentalHoldBadges = $this->changeRentalHoldBadgesFor(collect($jobSchedules->items()));

        return view('operational.job-schedules.index', compact(
            'jobSchedules', 'technicians', 'teams', 'viewMode',
            'canSuspend', 'canDPF', 'canUnpostBA', 'canUnpostIssue',
            'canUnassignTeam', 'canMaterialAssign', 'canUnassignMaterial',
            'canPrint', 'canAssignTeam', 'suspensionBadges', 'changeRentalHoldBadges', 'issuedAtByJob'
        ));
    }

    /**
     * @return array<int, array{rooms: string, since: string}> job_schedules.id => badge
     */
    private function suspensionBadgesFor(\Illuminate\Support\Collection $jobs): array
    {
        if ($jobs->isEmpty() || ! \Illuminate\Support\Facades\Schema::hasTable('contract_room_suspensions')) {
            return [];
        }

        $contractIds = \App\Models\JobAdvice::whereIn('id', $jobs->pluck('job_advice_id')->filter()->unique())
            ->pluck('contract_id', 'id');
        // 3 Des 2026: job di periode suspend tetap terkunci walau room sudah di-unsuspend.
        $suspendedContracts = \App\Models\ContractRoomSuspension::query()
            ->locksAnyJob()
            ->whereIn('contract_id', $contractIds->filter()->unique())
            ->pluck('contract_id')
            ->unique()
            ->flip();
        if ($suspendedContracts->isEmpty()) {
            return [];
        }

        $service = app(\App\Services\Operational\ContractRoomSuspensionService::class);
        $badges = [];
        foreach ($jobs as $job) {
            $contractId = $contractIds[$job->job_advice_id] ?? null;
            if ($contractId && $suspendedContracts->has($contractId) && ($badge = $service->jobSuspensionBadge($job))) {
                $badges[$job->id] = $badge;
            }
        }

        return $badges;
    }

    /**
     * Hold aktif dibaca sekali; tanpa hold, nol query per baris. Baris Room View adalah
     * JobScheduleRoom, badge-nya tetap per job (DR 29 Des 2026: Room View error 500).
     *
     * @return array<int, array{rooms: string, job_advices: string, all_rooms: bool}> job_schedules.id => badge
     */
    private function changeRentalHoldBadgesFor(\Illuminate\Support\Collection $rows): array
    {
        $holds = app(\App\Services\Operational\ChangeRentalHoldService::class);
        if ($holds->activeHolds()->isEmpty()) {
            return [];
        }

        return $rows->map(fn ($row) => $row instanceof JobSchedule ? $row : $row->jobSchedule)
            ->filter()
            ->keyBy('id')
            ->map(fn ($job) => $holds->jobHoldBadge($job))
            ->filter()
            ->all();
    }

    private function attachGroupedRoomsToJobs($jobSchedules): void
    {
        $jobs = collect($jobSchedules->items());

        foreach ($jobs->whereNull('job_advice_id') as $job) {
            $job->setRelation('allGroupedRooms', $job->jobScheduleRooms);
        }

        $groupedSeedJobs = $jobs
            ->filter(fn ($job) => $job->job_advice_id)
            ->groupBy(fn ($job) => $this->buildJobGroupingKey($job))
            ->map->first();

        if ($groupedSeedJobs->isEmpty()) {
            return;
        }

        $siblingJobs = JobSchedule::with([
                'room',
                'jobScheduleRooms',
                'jobAssignSchedules.team',
                'jobAssignSchedules.jobAssignMaterialIssues.materialIssue.items',
            ])
            ->whereIn('job_advice_id', $groupedSeedJobs->pluck('job_advice_id')->unique()->values())
            ->whereIn('building_id', $groupedSeedJobs->pluck('building_id')->filter()->unique()->values())
            ->whereIn('type', $groupedSeedJobs->pluck('type')->filter()->unique()->values())
            ->whereNull('deleted_at')
            ->get();

        $siblingsByKey = $siblingJobs->groupBy(fn ($job) => $this->buildJobGroupingKey($job));

        $roomsByJobScheduleId = \App\Models\JobScheduleRoom::with([
                'jobSchedule' => function ($q) {
                    $q->select('id', 'job_number', 'status')
                        ->with(['jobAssignSchedules.team', 'jobAssignSchedules.jobAssignMaterialIssues.materialIssue.items']);
                },
                'jobSchedule.jobScheduleRooms',
            ])
            ->whereIn('job_schedule_id', $siblingJobs->pluck('id')->unique()->values())
            ->get()
            ->groupBy('job_schedule_id');

        foreach ($groupedSeedJobs as $job) {
            $key = $this->buildJobGroupingKey($job);
            $siblings = $siblingsByKey->get($key, collect([$job]));

            $rooms = $siblings->pluck('id')
                ->flatMap(fn ($siblingId) => $roomsByJobScheduleId->get($siblingId, collect()))
                ->values();

            if ($rooms->isEmpty()) {
                $rooms = $siblings->map(function ($js) {
                    $room = new \App\Models\JobScheduleRoom();
                    $room->room_name = $js->room_name ?? $js->room->room_name ?? 'Unknown Room';
                    $room->setRelation('jobSchedule', $js);

                    return $room;
                })->values();
            }

            $job->setRelation('allGroupedRooms', $rooms);
        }
    }

    private function buildJobGroupingKey(JobSchedule $job): string
    {
        $jobNumber = trim((string) ($job->job_number ?? ''));

        return implode('|', [
            $job->job_advice_id ?? 'no-ja',
            $job->building_id ?? 'no-building',
            $job->type ?? 'no-type',
            // Kunjungan, bukan nomor periode mentah (lihat JobSchedule::serviceVisitKey()).
            $job->serviceVisitKey(),
            $jobNumber !== '' ? "job:{$jobNumber}" : 'job:unassigned'.$this->unassignedServiceFlowMarker($job),
        ]);
    }

    /**
     * QA 26 Nov 2026 (JA BLP-JA/26-11/0007): Job Check Unit Only Ruang-1 dan CSR Ruang-2 punya JA,
     * gedung, tipe (service_first) dan periode yang sama, sehingga tampil sebagai SATU baris "Job
     * Check" dan Material Assign untuk CSR Ruang-2 ditolak ("Aksi Tidak Sesuai"). Job Check Unit
     * Only dibuat dengan material_checked = true; selama belum bernomor itulah pembedanya.
     * Harus sama dengan groupByRaw di index().
     */
    private function unassignedServiceFlowMarker(JobSchedule $job): string
    {
        $type = strtolower(trim((string) ($job->type ?? '')));

        return in_array($type, ['service', 'service_first', 'service_routine'], true) && (bool) $job->material_checked
            ? '|flow:prechecked'
            : '';
    }

    /**
     * Kunci nomor JS bersama saat Material Assign: sama dengan baris NEW JOB di Job View
     * (buildJobGroupingKey tanpa job_number). Ruangan dalam satu periode service bisa punya
     * schedule_date berbeda (tanggal service berikutnya dihitung per ruangan), dan dulu kuncinya
     * schedule_date - satu baris NEW JOB pecah jadi beberapa nomor JS setelah Material Assign.
     * Job tanpa period tetap dipisah per tanggal seperti sebelumnya.
     *
     * QA batch 4 + klien 28 Nov 2026: period dihitung per seri rental. Kunjungannya diambil dari
     * JobSchedule::serviceVisitKey() (jarak hari dari service pertama, diturunkan dari period —
     * tetap bukan schedule_date): seri berbeda yang jatuh di bulan yang sama berbagi satu nomor JS,
     * bulan berbeda tidak. Untuk job service bulanan/data lama kuncinya setara period seperti dulu.
     */
    private function materialAssignBatchKey(JobSchedule $job): string
    {
        $visit = filled($job->period)
            ? $job->serviceVisitKey()
            : 'date:'.($job->schedule_date ? $job->schedule_date->format('Y-m-d') : 'nodate');

        return implode('|', [
            $job->job_advice_id ?? 'manual',
            $job->building_id ?? '0',
            $job->type,
            $visit,
        ]).$this->unassignedServiceFlowMarker($job);
    }

    private function applyDisplayContractNumberFilter($query, string $value, string $viewMode): void
    {
        $applyToJob = function ($jobQuery) use ($value) {
            $jobQuery->where(function ($contractQuery) use ($value) {
                $contractQuery->where('contract_number', 'like', "%{$value}%")
                    ->orWhere(function ($installFreeQuery) use ($value) {
                        $installFreeQuery
                            ->where(function ($typeQuery) {
                                $typeQuery->whereRaw("LOWER(REPLACE(COALESCE(type, ''), ' ', '_')) = ?", ['install_free'])
                                    ->orWhereHas('jobAdvice', function ($jobAdviceQuery) {
                                        $jobAdviceQuery->whereRaw("LOWER(REPLACE(COALESCE(type, ''), ' ', '_')) = ?", ['install_free']);
                                    });
                            })
                            ->where(function ($quotationQuery) use ($value) {
                                $quotationQuery->where('quotation_number', 'like', "%{$value}%")
                                    ->orWhereHas('jobAdvice.quotation', function ($jobAdviceQuotationQuery) use ($value) {
                                        $jobAdviceQuotationQuery->where('quotation_number', 'like', "%{$value}%");
                                    });
                            });
                    });
            });
        };

        if ($viewMode === 'room') {
            $query->whereHas('jobSchedule', $applyToJob);
            return;
        }

        $applyToJob($query);
    }

    private function normalizeSelectedJobScheduleRoomIds(array $roomIds): array
    {
        return collect($roomIds)
            ->filter(fn ($roomId) => is_numeric($roomId))
            ->map(fn ($roomId) => (int) $roomId)
            ->filter(fn ($roomId) => $roomId > 0)
            ->unique()
            ->values()
            ->all();
    }

    private function ensureMaterialAssignForSelectedRooms(array $roomIds, array &$batchJobNumbers = [], ?\Illuminate\Support\Collection $noMaterialJobs = null): void
    {
        $roomIds = $this->normalizeSelectedJobScheduleRoomIds($roomIds);
        if (empty($roomIds)) {
            return;
        }

        $suspensions = app(\App\Services\Operational\ContractRoomSuspensionService::class);
        $changeRentalHolds = app(\App\Services\Operational\ChangeRentalHoldService::class);
        $rooms = \App\Models\JobScheduleRoom::with(['jobSchedule.jobAdvice'])
            ->whereIn('id', $roomIds)
            ->get()
            ->filter(fn ($room) => $room->jobSchedule)
            // QA 23 Nov: ruangan yang di-SUSPEND dari kontrak tidak ikut Material Assign.
            ->reject(fn ($room) => $suspensions->isJobScheduleRoomSuspended($room, $room->jobSchedule))
            // Tim 3 Des 2026: ruangan yang di-HOLD karena Ganti Rental juga tidak.
            ->reject(fn ($room) => $changeRentalHolds->isJobScheduleRoomHeld($room, $room->jobSchedule));

        if ($rooms->isEmpty()) {
            return;
        }

        $documentNumberService = app(\App\Services\DocumentNumberService::class);

        foreach ($rooms->groupBy(fn ($room) => $this->buildJobGroupingKey($room->jobSchedule)) as $groupRooms) {
            $jobs = $groupRooms
                ->map(fn ($room) => $room->jobSchedule)
                ->filter()
                ->unique('id')
                ->values();

            if ($jobs->isEmpty()) {
                continue;
            }

            $firstJob = $jobs->first();
            $batchKey = $this->materialAssignBatchKey($firstJob);
            $sharedJobNumber = $jobs->pluck('job_number')->filter()->first() ?? ($batchJobNumbers[$batchKey] ?? null);

            if (!$sharedJobNumber) {
                $docType = $this->documentTypeForJobSchedule($firstJob);

                $sharedJobNumber = $documentNumberService->generate(
                    $docType,
                    null,
                    $firstJob->building_id,
                    $firstJob->jobAdvice?->contract_id ?? null,
                    $firstJob->jobAdvice?->quotation_id ?? null,
                    null,
                    null,
                    null,
                    $firstJob->schedule_date
                );
            }

            $batchJobNumbers[$batchKey] = $sharedJobNumber;

            foreach ($jobs as $job) {
                if (!in_array($job->status, ['new_job', 'scheduled', 'assign_material', 'barang_dipersiapkan'], true)) {
                    continue;
                }

                if ($this->jobScheduleSkipsMaterialAssignment($job)) {
                    continue;
                }

                $stateBeforeAssign = $job->only(['job_number', 'status', 'assign_date']);

                $job->update([
                    'job_number' => $sharedJobNumber,
                    'status' => 'assign_material',
                    'assign_date' => $job->assign_date ?: now()->toDateString(),
                    'updated_by' => Auth::id(),
                ]);

                $jobAssignSchedule = \App\Models\JobAssignSchedule::firstOrCreate(
                    [
                        'job_schedule_id' => $job->id,
                        'team_id' => null,
                    ],
                    [
                        'assigned_by' => Auth::id(),
                        'assigned_date' => now()->toDateString(),
                        'status' => 'assigned',
                        'notes' => 'Auto-created via Material Assign selected room sync',
                        'created_by' => Auth::id(),
                        'updated_by' => Auth::id(),
                    ]
                );

                if ($jobAssignSchedule->status === 'cancelled') {
                    $jobAssignSchedule->update([
                        'status' => 'assigned',
                        'assigned_by' => Auth::id(),
                        'assigned_date' => now()->toDateString(),
                        'updated_by' => Auth::id(),
                    ]);
                }

                $roomIdsForJob = $groupRooms
                    ->where('job_schedule_id', $job->id)
                    ->pluck('id')
                    ->values()
                    ->all();

                $this->autoCreateMaterialIssue($jobAssignSchedule, $roomIdsForJob);

                if (! $this->revertMaterialAssignWithoutMaterial($job, $jobAssignSchedule, $stateBeforeAssign, $jobAssignSchedule->wasRecentlyCreated)) {
                    $noMaterialJobs?->put($job->id, $this->materialAssignNoMaterialLabel($job));
                }
            }
        }
    }

    /**
     * Material Assign memberi nomor JS dan status Material Assign SEBELUM material dibuat.
     * Kalau autoCreateMaterialIssue() pulang tanpa material sama sekali (paling sering:
     * rental ruangan belum punya produk di Master Rental), job dikembalikan ke keadaan
     * semula. Dulu job dibiarkan bernomor + berstatus Material Assign tanpa material, dan
     * ruangannya tampil "NEW JOB" di daftar (JobScheduleRoom::resolveStatusLogicKey).
     *
     * Returns true bila job ini punya material (proses boleh lanjut).
     */
    private function revertMaterialAssignWithoutMaterial(JobSchedule $job, $jobAssignSchedule, array $stateBeforeAssign, bool $createdAssignSchedule): bool
    {
        $hasMaterial = \App\Models\JobAssignMaterialIssue::whereHas('jobAssignSchedule', fn ($q) => $q->where('job_schedule_id', $job->id))
            ->exists();

        if ($hasMaterial) {
            return true;
        }

        $job->update($stateBeforeAssign + ['updated_by' => Auth::id()]);

        if ($createdAssignSchedule && $jobAssignSchedule) {
            $jobAssignSchedule->delete();
        }

        return false;
    }

    private function materialAssignNoMaterialLabel(JobSchedule $job): string
    {
        $job->loadMissing('jobScheduleRooms.jobAdviceRooms.rentalProduct', 'jobScheduleRooms.jobAdviceRoom.rentalProduct');

        $rooms = $job->jobScheduleRooms->pluck('room_name')->filter()->unique()->implode(', ');
        $rentals = $job->jobScheduleRooms
            ->flatMap(function ($room) {
                $links = $room->jobAdviceRooms->isNotEmpty() ? $room->jobAdviceRooms : collect([$room->jobAdviceRoom]);

                return $links->filter()->map(fn ($jar) => $jar->rentalProduct?->rental_name);
            })
            ->filter()
            ->unique()
            ->implode(', ');

        return trim(($job->display_type ?? $job->type) . ' ruangan ' . ($rooms ?: '-')
            . ($rentals !== '' ? " (rental: {$rentals})" : ''));
    }

    private function getIndexFilterOptions(): array
    {
        return [
            Cache::remember('job-schedules:filters:technicians:v2', now()->addMinutes(5), function () {
                return User::withoutGlobalScope('autoFilter')
                    ->where('is_active', true)
                    ->where('roles', 'technician')
                    ->orderBy('name')
                    ->get(['id', 'name']);
            }),
            Cache::remember('job-schedules:filters:teams:v2', now()->addMinutes(5), function () {
                return Team::withoutGlobalScope('autoFilter')
                    ->where('active_status', true)
                    ->orderBy('team_name')
                    ->get(['id', 'team_name']);
            }),
        ];
    }
    
    public function extendDay(Request $request, $id)
    {
        $request->validate([
            'new_date' => 'required|date|after:today'
        ]);
        
        $jobSchedule = JobSchedule::findOrFail($id);
        
        // Logic to update expected date or schedule date
        $jobSchedule->expected_date = $request->new_date; 
        $jobSchedule->save();
        
        return response()->json(['status' => 'success', 'message' => 'Job extended successfully']);
    }

    /**
     * Helper to sync team_id to Inventory Issuing records
     * derived from job schedule's material issues.
     */
    private function syncTeamToInventoryIssuing($jobScheduleId, $teamId)
    {
        try {
            // Find material issues linked to this job schedule
            // via JobAssignSchedule -> JobAssignMaterialIssue -> MaterialIssue
            $materialIssueNumbers = \App\Models\MaterialIssue::whereHas('jobAssignMaterialIssues.jobAssignSchedule', function($q) use ($jobScheduleId) {
                $q->where('job_schedule_id', $jobScheduleId);
            })->pluck('issue_number')->toArray();
            
            if (empty($materialIssueNumbers)) {
                return;
            }
            
            // Update Inventory Issuing records linked by reference_no
            $updated = \App\Models\InventoryIssuing::whereIn('reference_no', $materialIssueNumbers)
                ->update(['team_id' => $teamId]);
                
            if ($updated > 0) {
                \Log::info("Synced Team ID " . ($teamId ?? 'NULL') . " to {$updated} Inventory Issuing record(s) for Job Schedule ID {$jobScheduleId}");
            }
            
        } catch (\Exception $e) {
            \Log::error("Failed to sync team to inventory issuing for Job Schedule ID {$jobScheduleId}: " . $e->getMessage());
            // Non-critical, don't throw
        }
    }

    private function getJobAdviceRoomPhysicalKey($jaRoom): string
    {
        $buildingId = $jaRoom->contractRoom?->room?->building_id
            ?? $jaRoom->quotationRoom?->room?->building_id
            ?? $jaRoom->contractRoom?->building_id
            ?? $jaRoom->quotationRoom?->building_id
            ?? 'no-building';

        $roomId = $jaRoom->contractRoom?->room_id
            ?? $jaRoom->quotationRoom?->room_id
            ?? $jaRoom->room_id
            ?? null;

        if ($roomId) {
            return "room:{$buildingId}:{$roomId}";
        }

        return 'name:' . $buildingId . ':' . strtolower(trim((string) $jaRoom->room_name));
    }

    private function getJobAdviceRoomPhysicalRoomId($jaRoom): ?int
    {
        return $jaRoom->contractRoom?->room_id
            ?? $jaRoom->quotationRoom?->room_id
            ?? $jaRoom->room_id
            ?? null;
    }

    private function syncJobScheduleRoomsFromJobAdvice(JobSchedule $jobSchedule, $jobAdvice, ?string $linkColumn = null, ?array $onlyPhysicalRoomIds = null, ?array $onlyJobAdviceRoomIds = null): void
    {
        $jobAdvice->loadMissing([
            'rooms.contractRoom.room',
            'rooms.quotationRoom.room',
            'rooms.rentalProduct',
        ]);

        $allowedRoomIds = $onlyPhysicalRoomIds === null
            ? null
            : array_values(array_unique(array_filter(array_map('intval', $onlyPhysicalRoomIds))));
        $allowedJobAdviceRoomIds = $onlyJobAdviceRoomIds === null
            ? null
            : array_values(array_unique(array_filter(array_map('intval', $onlyJobAdviceRoomIds))));

        $sourceRooms = $jobAdvice->rooms;
        if ($allowedRoomIds !== null) {
            $sourceRooms = $sourceRooms->filter(function ($jaRoom) use ($allowedRoomIds) {
                $physicalRoomId = $this->getJobAdviceRoomPhysicalRoomId($jaRoom);

                return $physicalRoomId && in_array((int) $physicalRoomId, $allowedRoomIds, true);
            });
        }
        if ($allowedJobAdviceRoomIds !== null) {
            $sourceRooms = $sourceRooms->whereIn('id', $allowedJobAdviceRoomIds);
        }
        if ($linkColumn === 'service_job_schedule_id') {
            $serviceEligibleRooms = $sourceRooms
                ->reject(fn ($jaRoom) => $this->jobAdviceRoomShouldGenerateUnitOnlyCheck($jaRoom))
                ->values();

            if ($serviceEligibleRooms->isNotEmpty()) {
                $sourceRooms = $serviceEligibleRooms;
            }
        }

        if ($sourceRooms->isEmpty()) {
            \Log::warning("No eligible Job Advice rooms to sync for job schedule {$jobSchedule->id}", [
                'job_number' => $jobSchedule->job_number,
                'job_advice_id' => $jobAdvice->id ?? null,
                'allowed_room_ids' => $allowedRoomIds,
                'allowed_job_advice_room_ids' => $allowedJobAdviceRoomIds,
            ]);

            return;
        }

        $groups = $sourceRooms->groupBy(fn ($jaRoom) => $this->getJobAdviceRoomPhysicalKey($jaRoom));
        $userId = Auth::id() ?? \App\Models\User::first()?->id;

        foreach ($groups as $roomGroup) {
            $primaryJaRoom = $roomGroup->first();

            if ($linkColumn) {
                foreach ($roomGroup as $jaRoom) {
                    $jaRoom->update([$linkColumn => $jobSchedule->id]);
                }
            }

            $jobScheduleRoom = \App\Models\JobScheduleRoom::firstOrCreate(
                [
                    'job_schedule_id' => $jobSchedule->id,
                    'job_advice_room_id' => $primaryJaRoom->id,
                ],
                [
                    'room_name' => $primaryJaRoom->room_name,
                    'room_id' => $this->getJobAdviceRoomPhysicalRoomId($primaryJaRoom),
                    'status' => 'pending',
                    'material_return_status' => 'not_required',
                    'notes' => null, // UAT 24 Nov 2026: jumlah rental tak lagi ditulis (tampil sebagai Rental Remark)
                    'created_by' => $userId,
                    'updated_by' => $userId,
                ]
            );

            if (! $jobScheduleRoom->wasRecentlyCreated) {
                $jobScheduleRoom->fill([
                    'room_name' => $jobScheduleRoom->room_name ?: $primaryJaRoom->room_name,
                    'room_id' => $jobScheduleRoom->room_id ?: $this->getJobAdviceRoomPhysicalRoomId($primaryJaRoom),
                    'updated_by' => $userId,
                ])->save();
            }

            // Rental yang SUDAH punya baris job_schedule_rooms sendiri di job ini tidak
            // ikut ditautkan ke baris ruangan lain. Tanpa penjagaan ini rentalnya muncul
            // dua kali: sekali menempel di baris rental tetangga (kolom Rental jadi
            // "VirusGuard 880-1 ..., ADS 250 ...") dan sekali lagi sebagai barisnya
            // sendiri — di web maupun di daftar produk kartu APK.
            $ownedByOtherRoomIds = \App\Models\JobScheduleRoom::query()
                ->where('job_schedule_id', $jobSchedule->id)
                ->where('id', '!=', $jobScheduleRoom->id)
                ->whereIn('job_advice_room_id', $roomGroup->pluck('id'))
                ->pluck('job_advice_room_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            // Sync ini dijalankan berulang, jadi tautan duplikat yang sudah telanjur
            // tersimpan ikut dilepas di sini — bukan cuma dicegah untuk yang baru.
            if (! empty($ownedByOtherRoomIds)) {
                \App\Models\JobScheduleRoomRental::query()
                    ->where('job_schedule_room_id', $jobScheduleRoom->id)
                    ->where('job_advice_room_id', '!=', $primaryJaRoom->id)
                    ->whereIn('job_advice_room_id', $ownedByOtherRoomIds)
                    ->delete();
            }

            $isFirst = true;
            foreach ($roomGroup as $jaRoom) {
                if ($jaRoom->id !== $primaryJaRoom->id && in_array((int) $jaRoom->id, $ownedByOtherRoomIds, true)) {
                    continue;
                }

                $rentalLink = \App\Models\JobScheduleRoomRental::withTrashed()->firstOrNew([
                    'job_schedule_room_id' => $jobScheduleRoom->id,
                    'job_advice_room_id' => $jaRoom->id,
                ]);
                $rentalLink->is_primary = $isFirst;
                $rentalLink->save();
                if (method_exists($rentalLink, 'trashed') && $rentalLink->trashed()) {
                    $rentalLink->restore();
                }
                $isFirst = false;
            }
        }
    }

    /**
     * Resolve the correct job status after team unassignment.
     * Priority:
     * 1. Preserve advanced execution statuses
     * 2. Follow linked Inventory Issuing status (ready/prep/issued)
     * 3. Fall back to Material Issue status
     * 4. Fall back to material link existence
     */
    private function determineStatusAfterTeamUnassign(JobSchedule $jobSchedule): string
    {
        $advancedStatuses = ['barang_diambil', 'teknisi_tiba_dilokasi', 'meninggalkan_lokasi', 'in_progress', 'suspend', 'dpf'];
        if (in_array($jobSchedule->status, $advancedStatuses, true)) {
            return $jobSchedule->status;
        }

        $materialIssues = \App\Models\MaterialIssue::whereHas('jobAssignMaterialIssues.jobAssignSchedule', function($q) use ($jobSchedule) {
            $q->where('job_schedule_id', $jobSchedule->id);
        })->get();

        if ($materialIssues->isNotEmpty()) {
            $issueNumbers = $materialIssues->pluck('issue_number')->filter()->values();

            if ($issueNumbers->isNotEmpty()) {
                $inventoryIssuings = \App\Models\InventoryIssuing::whereIn('reference_no', $issueNumbers->all())->get();

                if ($inventoryIssuings->contains(fn ($issuing) => in_array($issuing->status, ['sent', 'received'], true))) {
                    return 'barang_diambil';
                }

                if ($inventoryIssuings->contains(fn ($issuing) => $issuing->status === 'processed')) {
                    return 'barang_siap_diambil';
                }

                if ($inventoryIssuings->contains(fn ($issuing) => $issuing->status === 'pending')) {
                    return 'barang_dipersiapkan';
                }
            }

            if ($materialIssues->contains(fn ($issue) => $issue->status === 'issued')) {
                return 'barang_diambil';
            }

            $assignmentIds = \App\Models\JobAssignSchedule::where('job_schedule_id', $jobSchedule->id)
                ->where('status', '!=', 'cancelled')
                ->pluck('id');

            $hasPreparedMaterialItems = $assignmentIds->isNotEmpty()
                && \App\Models\MaterialIssueItem::whereIn('material_issue_id', $materialIssues->pluck('id')->all())
                    ->whereIn('job_assign_schedule_id', $assignmentIds->all())
                    ->exists();

            if ($hasPreparedMaterialItems) {
                return 'barang_dipersiapkan';
            }

            if ($materialIssues->contains(fn ($issue) => in_array($issue->status, ['approved', 'pending', 'draft', 'out_of_stock'], true))) {
                return 'assign_material';
            }

            return 'assign_material';
        }

        $hasMaterialLink = \App\Models\JobAssignMaterialIssue::whereHas('jobAssignSchedule', function($q) use ($jobSchedule) {
            $q->where('job_schedule_id', $jobSchedule->id);
        })->exists();

        return $hasMaterialLink ? 'assign_material' : 'new_job';
    }

    public function unassignTeam(Request $request, $id)
    {
        // Cancel Assignment Only (Non-Destructive)
        // MOM: Modified to handle Grouped Jobs (Shared Job Number)
        // Ensure all jobs sharing the same Job Number are unassigned together.
        
        $jobSchedule = JobSchedule::findOrFail($id);
        
        // 1. Protection: Check if job is already done
        if (in_array($jobSchedule->status, ['done_job', 'completed'])) {
            return response()->json([
                'status' => 'error', 
                'message' => "Job ({$jobSchedule->job_number}) sudah berstatus 'Done Job' dan tidak bisa di-unassign."
            ], 422);
        }

        // Find all siblings based on Job View Grouping (Same JA + Building + Type)
        $targets = collect([$jobSchedule]);
        
        if ($jobSchedule->job_advice_id) {
            $siblingsQuery = JobSchedule::where('job_advice_id', $jobSchedule->job_advice_id)
                ->where('building_id', $jobSchedule->building_id)
                ->where('type', $jobSchedule->type)
                ->where('id', '!=', $id)
                ->where('status', '!=', 'cancelled');
            
            // Add accurate period grouping to prevent unassigning future services.
            // QA batch 4: untuk job service, saudara = kunjungan yang sama (bisa beda nomor periode
            // bila seri rental lain jatuh di bulan yang sama) — lihat JobSchedule::serviceVisitKey().
            $jobSchedule->constrainToSameServiceVisit($siblingsQuery);

            // If room_ids is provided, filter siblings to only those rooms
            if ($request->has('room_ids')) {
                $siblingsQuery->whereIn('id', $request->room_ids);
            }

            $siblings = $siblingsQuery->get()
                ->filter(fn ($sibling) => $sibling->isSameServiceVisitAs($jobSchedule))
                ->values();

            $targets = $targets->merge($siblings);
            \Log::info("Unassign Team: Found " . $targets->count() . " linked jobs via Grouping (JA+Building+Type+Period)");
        }
        
        DB::beginTransaction();
        try {
            $count = 0;
            
            foreach ($targets as $targetJob) {
                // 1. Cancel Active Assignments
                $activeAssignments = \App\Models\JobAssignSchedule::where('job_schedule_id', $targetJob->id)
                    ->where('status', '!=', 'cancelled')
                    ->get();
                    
                foreach ($activeAssignments as $assignment) {
                    $assignment->update([
                        'status' => 'cancelled',
                        'notes' => ($assignment->notes ?? '') . "\n[UNASSIGNED] on " . now() . " by " . Auth::user()->name,
                        'updated_by' => Auth::id()
                    ]);
                }
                
                // 2. Reset Job Status
                $newStatus = $this->determineStatusAfterTeamUnassign($targetJob);

                $targetJob->status = $newStatus;
                $targetJob->job_number = ($newStatus !== 'new_job' && $newStatus !== 'scheduled') ? $targetJob->job_number : null;
                $targetJob->assign_date = null;
                $targetJob->internal_notes .= "\n[UNASSIGNED] Team unassigned on " . now() . " by " . Auth::user()->name . ". Status set to {$newStatus}.";
                $targetJob->save();
                
                // 3. Sync Inventory Issuing Team ID to NULL
                $this->syncTeamToInventoryIssuing($targetJob->id, null);
                
                $count++;
            }

            DB::commit();
            return response()->json(['status' => 'success', 'message' => "Team unassigned for {$count} job(s). Job ID preserved."]);
        } catch (\Exception $e) {
            DB::rollback();
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 500);
        }
    }

    public function unpostIssue(Request $request, $id)
    {
        // Revert to Assign Team
        $jobSchedule = JobSchedule::with(['jobAssignSchedules.jobAssignMaterialIssues.materialIssue.items.product', 'jobAssignSchedules.jobAssignMaterialIssues.materialIssue.warehouse'])
            ->findOrFail($id);

        if ($this->isRemoveJobType($jobSchedule->type)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Job Remove/RF tidak menggunakan alur material, sehingga Unpost Issue tidak dapat dilakukan. Gunakan Unassign Team jika perlu mengembalikan job ke New Job.',
            ], 422);
        }

        // Hengky 21 Des (MDO-CSR/26-12/0002): unpost menimpa meninggalkan_lokasi job asal
        // "Pekerjaan tidak selesai" -> job_number hilang, job lanjutan tak bisa menutupnya.
        if ($jobSchedule->allRoomsMovedToFollowUp()) {
            return response()->json([
                'status' => 'error',
                'message' => "Job {$jobSchedule->job_number} tidak bisa di-Unpost Issue: semua ruangannya sudah dipindahkan ke job lanjutan. Job ini otomatis menjadi Done setelah job lanjutannya selesai.",
            ], 422);
        }
            
        // Check if any material issue is already processed (Inventory Issuing status check)
        foreach ($jobSchedule->jobAssignSchedules as $jas) {
            foreach ($jas->jobAssignMaterialIssues as $jami) {
                if ($jami->materialIssue) {
                    $invIssuing = \App\Models\InventoryIssuing::where('reference_no', $jami->materialIssue->issue_number)->first();
                    if ($invIssuing && $invIssuing->status !== 'pending') {
                         return response()->json([
                            'status' => 'error', 
                            'message' => "Cannot unpost issue. Inventory Issuing {$invIssuing->issuing_number} is already {$invIssuing->status}."
                        ], 403);
                    }
                    
                    // Also check MaterialIssue status if no InvIssuing found but status implies processed?
                    // Generally 'issued' status implies InvIssuing exists. If it's 'approved' or 'pending', usually OK.
                }
            }
        }
        
        DB::beginTransaction();
        try {
            foreach ($jobSchedule->jobAssignSchedules as $jas) {
                foreach ($jas->jobAssignMaterialIssues as $jami) {
                    if ($jami->materialIssue) {
                        $materialIssue = $jami->materialIssue;
                        
                        // 1. Delete Inventory Issuing (pending only)
                        $invIssuing = \App\Models\InventoryIssuing::where('reference_no', $materialIssue->issue_number)->first();
                        if ($invIssuing) {
                             // Clean up any receiving created from this issuing
                             $linkedReceivings = \App\Models\InventoryReceiving::where('issuing_id', $invIssuing->id)
                                ->orWhere('reference_no', $invIssuing->issuing_number)
                                ->get();
                                
                             foreach ($linkedReceivings as $receiving) {
                                 $receiving->items()->forceDelete();
                                 $receiving->forceDelete();
                                 \Log::info("Deleted InventoryReceiving ID {$receiving->id} during unpost of MI {$materialIssue->issue_number}");
                             }

                             if ($invIssuing->status === 'pending') {
                                 $invIssuing->items()->delete();
                                 $invIssuing->delete();
                             }
                        }
                        
                        // 2. Revert Stock (Item-based) if status was 'issued'
                        if ($materialIssue->status === 'issued') {
                             $this->revertStockForMaterialIssue($materialIssue);
                        }
                        
                        // 3. Revert Material Issue status to pending (To allow editing)
                        // Note: Database columns issue_date and issued_by are NOT NULL, 
                        // so we keep existing values or keep them as is. Status 'pending' is enough.
                        $materialIssue->update([
                            'status' => 'pending',
                            'updated_by' => Auth::id()
                        ]);
                        
                        \Log::info("Reverted MaterialIssue {$materialIssue->issue_number} status to pending during unpost.");
                    }
                }
            }
            
            // Revert Job Status to assign_material (Ready to re-submit/re-edit)
            $jobSchedule->status = 'assign_material';
            $jobSchedule->material_checked = false; 
            $jobSchedule->material_checked_at = null;
            $jobSchedule->save();
            
            DB::commit();
            return response()->json(['status' => 'success', 'message' => 'Job issue unposted. Material status reverted to Pending. Stock returned. Job status reverted to Material Assign. You can now edit and re-submit the materials.']);
            
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['status' => 'error', 'message' => 'Failed to unpost issue: ' . $e->getMessage()], 500);
        }
    }

    public function unsuspend(Request $request, JobSchedule $jobSchedule)
    {
        if ($jobSchedule->status !== 'suspend') {
            return response()->json([
                'status' => 'error',
                'message' => 'Unsuspend hanya bisa dilakukan untuk job berstatus suspend.',
            ], 422);
        }

        $jobSchedule = $this->jobForSelectedRooms($jobSchedule, (array) $request->input('room_ids', []));

        $jobSchedule->load(['jobAssignSchedules.jobAssignMaterialIssues.materialIssue.items.product']);

        try {
            DB::beginTransaction();

            $this->cleanupMaterialAssignForUnsuspend($jobSchedule);

            \App\Models\JobAssignSchedule::where('job_schedule_id', $jobSchedule->id)
                ->where('status', '!=', 'cancelled')
                ->update([
                    'status' => 'cancelled',
                    'notes' => DB::raw("CONCAT(COALESCE(notes, ''), '\n[UNSUSPEND] Assignment cancelled while resetting suspended job to New Job.')"),
                    'updated_by' => Auth::id(),
                    'updated_at' => now(),
                ]);

            \App\Models\JobScheduleRoomAssignment::where('job_schedule_id', $jobSchedule->id)
                ->where('status', '!=', 'cancelled')
                ->update([
                    'status' => 'cancelled',
                    'updated_by' => Auth::id(),
                    'updated_at' => now(),
                    'deleted_at' => now(),
                ]);

            \App\Models\JobScheduleRoom::where('job_schedule_id', $jobSchedule->id)
                ->update([
                    'status' => \App\Models\JobScheduleRoom::STATUS_PENDING,
                    'completed_at' => null,
                    'completed_by' => null,
                    'updated_by' => Auth::id(),
                    'updated_at' => now(),
                ]);

            \App\Models\JobReport::where('job_schedule_id', $jobSchedule->id)
                ->update([
                    'completed_at' => null,
                    'updated_at' => now(),
                ]);

            $jobSchedule->update([
                'job_number' => null,
                'status' => 'new_job',
                'assign_date' => null,
                'issue_date' => null,
                'ba_date' => null,
                'ba_number' => null,
                'started_at' => null,
                'completed_at' => null,
                'assigned_technician_id' => null,
                'work_status' => 'not_started',
                'material_checked' => false,
                'material_checked_at' => null,
                'internal_notes' => trim(($jobSchedule->internal_notes ? $jobSchedule->internal_notes . "\n" : '') . '[UNSUSPEND] Reset from suspend to New Job by ' . (Auth::user()?->name ?? 'system') . ' at ' . now()->format('Y-m-d H:i:s') . '. Job number, team, material assign, and BA cleared.'),
                'updated_by' => Auth::id(),
            ]);

            $this->syncTeamToInventoryIssuing($jobSchedule->id, null);

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Job berhasil di-unsuspend dan dikembalikan ke New Job.',
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error("Failed to unsuspend job {$jobSchedule->id}: " . $e->getMessage());

            return response()->json([
                'status' => 'error',
                'message' => 'Gagal unsuspend job: ' . $e->getMessage(),
            ], 500);
        }
    }

    private function cleanupMaterialAssignForUnsuspend(JobSchedule $jobSchedule): void
    {
        $assignments = \App\Models\JobAssignSchedule::with(['jobAssignMaterialIssues.materialIssue.items.product'])
            ->where('job_schedule_id', $jobSchedule->id)
            ->get();

        foreach ($assignments as $assignment) {
            foreach ($assignment->jobAssignMaterialIssues as $link) {
                $materialIssue = $link->materialIssue;
                if (!$materialIssue) {
                    $link->delete();
                    continue;
                }

                $inventoryIssuing = \App\Models\InventoryIssuing::where('reference_no', $materialIssue->issue_number)->first();
                if ($inventoryIssuing && $inventoryIssuing->status !== 'pending') {
                    throw new \RuntimeException("Material issue {$materialIssue->issue_number} belum bisa dibersihkan karena Inventory Issuing {$inventoryIssuing->issuing_number} sudah {$inventoryIssuing->status}. Lakukan unpost issue/return material terlebih dahulu.");
                }

                if ($materialIssue->status === 'issued') {
                    $this->revertStockForMaterialIssue($materialIssue);
                }

                if ($inventoryIssuing) {
                    $linkedReceivings = \App\Models\InventoryReceiving::where('issuing_id', $inventoryIssuing->id)
                        ->orWhere('reference_no', $inventoryIssuing->issuing_number)
                        ->get();

                    foreach ($linkedReceivings as $receiving) {
                        $receiving->items()->forceDelete();
                        $receiving->forceDelete();
                    }

                    $inventoryIssuing->items()->delete();
                    $inventoryIssuing->delete();
                }

                $materialIssue->items()->delete();
                $materialIssue->delete();
                $link->delete();
            }
        }
    }
    
    private function revertStockForMaterialIssue($materialIssue)
    {
        if (!$materialIssue->warehouse_id || $materialIssue->items->isEmpty()) return;
        
        foreach ($materialIssue->items as $item) {
            if (!$item->product_id || $item->quantity <= 0) continue;
            
            // Find Warehouse Product
            $whProduct = \App\Models\WarehouseProduct::where('warehouse_id', $materialIssue->warehouse_id)
                ->where('master_product_id', $item->product_id)
                ->first();
                
            if (!$whProduct) {
                $masterProduct = \App\Models\MasterProduct::find($item->product_id);
                $whProduct = \App\Models\WarehouseProduct::create([
                    'warehouse_id' => $materialIssue->warehouse_id,
                    'master_product_id' => $item->product_id,
                    'quantity' => 0,
                    'minimum_stock' => $masterProduct->minimum_stock ?? 0,
                    'maximum_stock' => $masterProduct->maximum_stock ?? 0,
                    'created_by' => Auth::id(),
                    'updated_by' => Auth::id()
                ]);
            }
            
            // Add Stock Back
            $whProduct->increment('quantity', $item->quantity);
            
            // Log Movement
            $movementData = [
                'warehouse_id' => $materialIssue->warehouse_id,
                'master_product_id' => $item->product_id,
                'movement_type' => 'in', // Return
                'quantity' => $item->quantity,
                'notes' => "Unpost Issue / Return from Job. MI: {$materialIssue->issue_number}",
                'created_by' => Auth::id(),
            ];
            
            // Add optional columns if schema allows (simplified check or try/catch)
            // Assuming simplified for brevity or standard fields
            \App\Models\InventoryMovement::create($movementData);
        }
    }

    public function suspendRoom(Request $request, $id)
    {
        $room = \App\Models\JobScheduleRoom::findOrFail($id);

        if ($room->status === \App\Models\JobScheduleRoom::STATUS_COMPLETED) {
            return response()->json([
                'status' => 'error',
                'message' => 'Room yang sudah completed tidak bisa di-suspend.',
            ], 422);
        }

        // UAT 24 Nov 2026: "Suspend Room" di daftar Job Schedule dulu hanya menandai job
        // (tanpa tanggal, tak tercatat di log suspend kontrak). Room yang punya room kontrak
        // kini di-suspend lewat ContractRoomSuspensionService - sama dengan tab Room & Rental
        // kontrak - mulai tanggal job ini, jadi job room itu di tanggal tsb dan sesudahnya
        // terkunci sampai di-unsuspend dari kontrak.
        $room->loadMissing(['jobSchedule.jobAdvice.contract', 'jobAdviceRoom']);
        $contract = $room->jobSchedule?->jobAdvice?->contract;
        $contractRoomId = $room->jobAdviceRoom?->contract_room_id
            ?? ($contract && $room->room_id
                ? \App\Models\ContractRoom::where('contract_id', $contract->id)->where('room_id', $room->room_id)->value('id')
                : null);
        if ($contract && $contractRoomId) {
            $suspensions = app(\App\Services\Operational\ContractRoomSuspensionService::class);
            $suspendDate = $suspensions->jobEffectiveDate($room->jobSchedule) ?? now()->toDateString();
            $suspensions->suspend($contract, [(int) $contractRoomId], $suspendDate, Auth::id(), 'Dari Job Schedule '.($room->jobSchedule->job_number ?: '#'.$room->job_schedule_id));

            return response()->json([
                'status' => 'success',
                'message' => 'Room di-suspend di kontrak '.$contract->contract_number.' mulai '.\App\Services\Operational\ContractRoomSuspensionService::formatDate($suspendDate).'. Unsuspend dari tab Room & Rental kontrak.',
            ]);
        }

        $room->update([
            // job_schedule_rooms.status enum only supports pending/in_progress/completed/cancelled.
            // Keep the room actionable and record the suspension in notes instead of writing an invalid enum.
            'status' => \App\Models\JobScheduleRoom::STATUS_PENDING,
            'notes' => trim(($room->notes ? $room->notes . "\n" : '') . '[SUSPEND] Room suspended by ' . (Auth::user()?->name ?? 'system') . ' at ' . now()->format('Y-m-d H:i:s')),
            'updated_by' => Auth::id(),
        ]);

        if ($room->jobSchedule && !in_array($room->jobSchedule->status, ['completed', 'done_job', 'cancelled'], true)) {
            $room->jobSchedule->update([
                'status' => 'suspend',
                'internal_notes' => trim(($room->jobSchedule->internal_notes ? $room->jobSchedule->internal_notes . "\n" : '') . '[SUSPEND] Room ' . ($room->room_name ?? $room->id) . ' suspended at ' . now()->format('Y-m-d H:i:s')),
                'updated_by' => Auth::id(),
            ]);
        }
        
        // Generate Transaction Code Logic here if needed for Room Level?
        
        return response()->json(['status' => 'success', 'message' => 'Room suspended.']);
    }

    public function assignRoom(Request $request, $id)
    {
        // Logic to assign specific room
        return response()->json(['status' => 'success', 'message' => 'Room assigned.']);
    }

    /**
     * Bulk unassign team from selected jobs
     * Resets jobs to new_job status and deletes pending material issues
     * Only works if Material Issue status is 'pending'
     * Syncs Inventory Issuing team to NULL
     */

    public function bulkUnassignTeam(Request $request)
    {
        if ($request->has('room_ids')) {
            $request->merge([
                'room_ids' => collect($request->input('room_ids', []))
                    ->filter(fn ($roomId) => is_numeric($roomId) && (int) $roomId > 0)
                    ->map(fn ($roomId) => (int) $roomId)
                    ->values()
                    ->all(),
            ]);
        }

        $request->validate([
            'ids' => 'nullable|array',
            'ids.*' => 'integer|exists:job_schedules,id',
            'room_ids' => 'nullable|array',
            'room_ids.*' => 'integer',
            'strict_selection' => 'nullable|boolean',
        ]);

        try {
            DB::beginTransaction();

            $successCount = 0;
            $actuallyUnassignedCount = 0; // Only counts jobs that actually had an active team to cancel
            $errors = [];

            // IMPORTANT: room_ids are JobScheduleRoom IDs, NOT Job IDs
            // We need to convert them to Job IDs first
            $targetIds = collect();
            $strictSelection = $request->boolean('strict_selection', false);

            if ($request->has('room_ids') && !empty($request->room_ids)) {
                // room_ids are JobScheduleRoom IDs - convert to Job IDs
                $jobScheduleRoomIds = $request->room_ids;
                
                // Get Job IDs from JobScheduleRoom
                $jobIdsFromRooms = \App\Models\JobScheduleRoom::whereIn('id', $jobScheduleRoomIds)
                    ->pluck('job_schedule_id')
                    ->unique()
                    ->toArray();
                
                $targetIds = collect($jobIdsFromRooms);
                
            } elseif ($request->has('ids') && !empty($request->ids)) {
                $targetIds = collect($request->ids);

                if ($strictSelection) {
                    $targetIds = $targetIds->unique()->values();
                } else {
                    // Expand selection to include siblings (same job number/advice)
                    foreach ($request->ids as $requestId) {
                        $job = JobSchedule::find($requestId);
                        if ($job && $job->job_advice_id) {
                            // Primary: Job Number
                            $q = JobSchedule::where('job_number', $job->job_number)
                                ->whereNull('deleted_at');
                            $siblings = $q->pluck('id');

                            // Fallback: Advice ID (Always check for split-jobs)
                            if (true) {
                                $qFallback = JobSchedule::where('job_advice_id', $job->job_advice_id)
                                    ->where('type', $job->type)
                                    ->whereNull('deleted_at');

                                // STRICT BUILDING FILTER
                                if ($job->building_id) {
                                    $qFallback->where('building_id', $job->building_id);
                                }

                                $fallback = $qFallback->pluck('id');

                                if ($fallback->count() > $siblings->count()) {
                                    $siblings = $fallback;
                                }
                            }

                            $targetIds = $targetIds->merge($siblings);
                        }
                    }
                }
            } else {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Tidak ada job yang dipilih.'
                ], 422);
            }
            
            $targetIds = $targetIds->unique();
            // NON-BLOCKING CHECK
            // Skip Done/Completed/Cancelled jobs only
            
            $validTargetIds = collect();
            $skippedCount = 0;
            
            foreach ($targetIds as $jobId) {
                $jobCheck = JobSchedule::find($jobId);
                if (!$jobCheck) continue;
                
                // Blacklist Check - only skip if status is done/completed/cancelled
                if (in_array($jobCheck->status, ['done_job', 'completed', 'cancelled'])) {
                     $skippedCount++;
                     continue;
                }
                
                // VALIDASI TEKNISI DI LOKASI - Mencegah tim dihapus jika teknisi sudah di lokasi atau sedang bekerja
                $activeStatuses = ['teknisi_tiba_dilokasi', 'in_progress', 'meninggalkan_lokasi', 'suspend', 'dpf'];
                if (in_array($jobCheck->status, $activeStatuses)) {
                    return response()->json([
                        'status' => 'error',
                        'message' => $jobCheck->allRoomsMovedToFollowUp()
                            ? "Job {$jobCheck->job_number} tidak perlu di-unassign: semua ruangannya sudah dipindahkan ke job lanjutan. Job ini otomatis menjadi Done setelah job lanjutannya selesai."
                            : "Tidak dapat unassign team: Teknisi untuk job {$jobCheck->job_number} sudah berada di lokasi / sedang mengerjakan. Bila pekerjaan tidak bisa diselesaikan, teknisi membuka job ini di aplikasi mobile, centang \"Tidak bisa menyelesaikan semua pekerjaan\", lalu tekan \"Selesaikan Pekerjaan\"."
                    ], 422);
                }
                
                $validTargetIds->push($jobId);
            }
            
            if ($validTargetIds->isEmpty()) {
                 return response()->json([
                    'status' => 'error',
                    'message' => "Tidak ada job yang valid. Semua job terpilih berstatus selesai."
                ], 422);
            }
            
            // Re-assign valid targets
            $targetIds = $validTargetIds;

            // MOM FIX: Removed Blocking Check for Issued Materials.
            // User confirmed: "Jika barang disiapkan, bisa saja ganti tim".
            // User confirmed: "Jika barang disiapkan, bisa saja ganti tim".
            // So we allow unassigning team even if materials are issued. 
            // The logic below will sync inventory issuing team to NULL.
            /*
            foreach ($targetIds as $jobId) {
                $jobCheck = JobSchedule::with(['jobAssignSchedules.jobAssignMaterialIssues.materialIssue'])->find($jobId);
                if ($jobCheck) {
                    foreach ($jobCheck->jobAssignSchedules as $jas) {
                        foreach ($jas->jobAssignMaterialIssues as $jami) {
                            if ($jami->materialIssue && $jami->materialIssue->status === 'issued') {
                                return response()->json([
                                    'status' => 'error',
                                    'message' => "Cannot unassign group: Job {$jobCheck->job_number} has issued materials. Please return materials first."
                                ], 422);
                            }
                        }
                    }
                }
            }
            */

            foreach ($targetIds as $jobId) {
                try {
                    $jobSchedule = JobSchedule::find($jobId);
                    
                    if (!$jobSchedule) {
                        continue;
                    }

                    // 1. Cancel Active Assignments
                    $activeAssignments = \App\Models\JobAssignSchedule::where('job_schedule_id', $jobSchedule->id)
                        ->where('status', '!=', 'cancelled')
                        ->get();

                    // Track jobs that actually had a team to unassign, for accurate success messaging.
                    // Jobs with no active assignments (e.g. NEW JOB siblings) still pass through the
                    // rest of the loop to keep existing reset behavior, but are not counted as
                    // "unassigned" since there was nothing to unassign.
                    $hadActiveTeam = $activeAssignments->isNotEmpty();

                    foreach ($activeAssignments as $assignment) {
                        $assignment->update([
                            'status' => 'cancelled',
                            'notes' => ($assignment->notes ?? '') . "\n[UNASSIGNED BULK] on " . now() . " by " . Auth::user()->name,
                            'updated_by' => Auth::id()
                        ]);
                    }

                    // 2. Clean up Granular Room Assignments (JobScheduleRoomAssignment)
                    // This ensures the "Assign Team" modal shows rooms as available
                    \App\Models\JobScheduleRoomAssignment::where('job_schedule_id', $jobSchedule->id)
                        ->where('status', '!=', 'cancelled')
                        ->update([
                            'status' => 'cancelled',
                            'updated_by' => Auth::id(),
                            'deleted_at' => now() // Soft delete to be sure
                        ]);

                    // 3. Sync Inventory Issuing Team ID to NULL
                    $this->syncTeamToInventoryIssuing($jobSchedule->id, null);

                    // 3. Reset job schedule status
                    $newStatus = $this->determineStatusAfterTeamUnassign($jobSchedule);

                    $newJobNumber = ($newStatus !== 'new_job' && $newStatus !== 'scheduled') ? $jobSchedule->job_number : null;
                    
                    $jobSchedule->update([
                        'status' => $newStatus,
                        'job_number' => $newJobNumber,
                        'assign_date' => null,
                        'internal_notes' => ($jobSchedule->internal_notes ?? '') . "\n[UNASSIGNED BULK] on " . now() . " by " . Auth::user()->name . ". Status set to {$newStatus}.",
                        'updated_by' => Auth::id()
                    ]);

                    $successCount++;
                    if ($hadActiveTeam) {
                        $actuallyUnassignedCount++;
                    }

                } catch (\Exception $e) {
                    $errors[] = "Job {$jobId}: " . $e->getMessage();
                }
            }

            if (!empty($errors)) {
                DB::rollBack();
                return response()->json([
                    'status' => 'error',
                    'message' => 'Some jobs failed to unassign: ' . implode(', ', $errors)
                ], 500);
            }

            DB::commit();

            // Report only jobs that actually had a team to unassign. Sibling NEW JOB rows
            // pulled in by the group-expansion logic are not "unassigned" — they had no team.
            return response()->json([
                'status' => 'success',
                'message' => "Successfully unassigned {$actuallyUnassignedCount} jobs."
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error("Bulk Unassign Error: " . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => 'System error: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Bulk Material Assign (Issue Job Number without team assignment)
     * For jobs with status 'new_job' or 'scheduled'
     */
    public function bulkMaterialAssign(Request $request)
    {
        $request->validate([
            'ids' => 'nullable|array',
            'ids.*' => 'integer|exists:job_schedules,id',
            'room_ids' => 'nullable|array',
            'room_ids.*' => 'integer'
        ]);

        if (empty($request->ids) && empty($request->room_ids)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Tidak ada data yang dipilih.'
            ], 422);
        }

        // Tim 4 Des 2026 (uji Pak Hengky, ADS-CSR/27-02/0001): job dilewati hanya bila SEMUA
        // room-nya di-suspend, jadi room suspend yang ikut dicentang tetap dibuatkan material.
        // Room SUSPEND / HOLD Ganti Rental kini dibuang dari pilihan sebelum diproses.
        $specificRoomIds = $request->room_ids ?? [];
        $skippedLockedRoomCount = 0;
        if (!empty($specificRoomIds)) {
            $lockedRoomIds = $this->lockedMaterialAssignRoomIds($specificRoomIds);
            if (!empty($lockedRoomIds)) {
                $skippedLockedRoomCount = count($lockedRoomIds);
                $specificRoomIds = array_values(array_filter(
                    $specificRoomIds,
                    fn ($roomId) => !in_array((int) $roomId, $lockedRoomIds, true)
                ));
            }

            if (empty($specificRoomIds)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Room yang dipilih sedang di-SUSPEND dari kontrak atau di-HOLD karena Ganti Rental, jadi tidak bisa di-Material Assign.',
                ], 422);
            }
        }

        try {
            DB::beginTransaction();

            $successCount = 0;
            $skippedCount = 0;
            $skippedNoMaterialFlowCount = 0;
            $skippedSuspendedCount = 0;
            // Job yang materialnya tidak terbentuk (mis. rental belum punya produk di Master
            // Rental). Job ini dikembalikan ke keadaan semula, bukan dibiarkan bernomor JS +
            // berstatus Material Assign tanpa material (ruangannya tampil NEW JOB).
            $noMaterialJobs = collect();
            $documentNumberService = app(\App\Services\DocumentNumberService::class);
            
            // Determine target Job IDs.
            $targetIds = collect();
            $strictSelection = $request->boolean('strict_selection', false);

            if (!empty($specificRoomIds)) {
                // room_ids are JobScheduleRoom IDs - convert to Job IDs
                $jobIdsFromRooms = \App\Models\JobScheduleRoom::whereIn('id', $specificRoomIds)
                    ->pluck('job_schedule_id')
                    ->unique()
                    ->toArray();
                
                $targetIds = collect($jobIdsFromRooms);
            } else {
                $targetIds = collect($request->ids);
                // Expand selection to include siblings only for legacy/group flows.
                // Material Assign from job schedule table must stay checkbox-based.
                if (!$strictSelection) {
                    foreach ($request->ids as $requestId) {
                        $job = JobSchedule::find($requestId);
                        if ($job && $job->job_advice_id) {
                             // Primary: Job Number
                             $q = JobSchedule::where('job_number', $job->job_number)
                                ->whereNull('deleted_at');
                             $siblings = $q->pluck('id');
                             
                             // Fallback: Advice ID (Always check for split-jobs)
                             $qFallback = JobSchedule::where('job_advice_id', $job->job_advice_id)
                                ->where('type', $job->type)
                                ->whereNull('deleted_at');
                             
                             // STRICT BUILDING FILTER
                             if ($job->building_id) {
                                 $qFallback->where('building_id', $job->building_id);
                             }
                                
                             $fallback = $qFallback->pluck('id');
                             
                             if ($fallback->count() > $siblings->count()) {
                                 $siblings = $fallback;
                             }

                            $targetIds = $targetIds->merge($siblings);
                        }
                    }
                }
            }

            $targetIds = $targetIds->unique();
            $batchJobNumbers = []; // Moved outside to be request-scoped but shared across loop
            foreach ($targetIds as $jobId) {
                // Load job with related data for material issue creation
                $job = JobSchedule::with(['jobAdvice.rooms.rentalProduct.rentalComponents', 'building'])->find($jobId);
                
                if (!$job) continue;

                if ($this->jobScheduleSkipsMaterialAssignment($job)) {
                    $skippedCount++;
                    $skippedNoMaterialFlowCount++;
                    continue;
                }

                // QA 23 Nov: ruangan yang di-SUSPEND dari kontrak tidak boleh di-Material Assign.
                if (app(\App\Services\Operational\ContractRoomSuspensionService::class)->jobBlockReason($job, true)) {
                    $skippedCount++;
                    $skippedSuspendedCount++;
                    continue;
                }

                // Validation: Only for new_job or scheduled
                // Job asal "Pekerjaan tidak selesai": ruangannya sudah dikerjakan di job lanjutan.
                if (!in_array($job->status, ['new_job', 'scheduled', 'assign_material', 'barang_dipersiapkan'])
                    || $job->allRoomsMovedToFollowUp()) {
                    $skippedCount++;
                    continue;
                }

                // If already assign_material, we might be adding more rooms OR it's a retry
                // But generally document number is generated once.
                
                $stateBeforeAssign = $job->only(['job_number', 'status', 'assign_date']);
                $createdAssignSchedule = false;

                if (!in_array($job->status, ['assign_material', 'barang_dipersiapkan'], true)) {
                    // Determine document type for Job Number generation
                    $docType = $this->documentTypeForJobSchedule($job);

                    // Generate NEW Job Number for this batch (or reuse if generated earlier in this loop for same context)
                    // We'll use a local cache for this request to keep batch jobs together
                    $batchKey = $this->materialAssignBatchKey($job);

                    if (isset($batchJobNumbers[$batchKey])) {
                        $sharedJobNumber = $batchJobNumbers[$batchKey];
                    } else {
                        $sharedJobNumber = $documentNumberService->generate(
                            $docType,
                            null,
                            $job->building_id,
                            $job->jobAdvice?->contract_id ?? null,
                            $job->jobAdvice?->quotation_id ?? null,
                            null,
                            null,
                            null,
                            $job->schedule_date
                        );
                        $batchJobNumbers[$batchKey] = $sharedJobNumber;
                    }

                    // Update Job Schedule
                    $job->update([
                        'job_number' => $sharedJobNumber,
                        'status' => 'assign_material',
                        'assign_date' => now()->toDateString(),
                        'updated_by' => Auth::id()
                    ]);

                    // Create JobAssignSchedule (WITHOUT TEAM)
                    $jobAssignSchedule = \App\Models\JobAssignSchedule::create([
                        'job_schedule_id' => $job->id,
                        'team_id' => null, // No team assigned yet
                        'assigned_by' => Auth::id(),
                        'assigned_date' => now()->toDateString(),
                        'status' => 'assigned',
                        'notes' => 'Auto-created via Material Assign (No Team)',
                        'created_by' => Auth::id(),
                        'updated_by' => Auth::id(),
                    ]);
                    $createdAssignSchedule = true;
                } else {
                    // If already exists, find the existing assign schedule
                    $jobAssignSchedule = \App\Models\JobAssignSchedule::where('job_schedule_id', $job->id)
                        ->whereNull('team_id')
                        ->first();
                     
                     if (!$jobAssignSchedule) {
                         // Should not happen if logic is correct, but create one just in case
                         $jobAssignSchedule = \App\Models\JobAssignSchedule::create([
                            'job_schedule_id' => $job->id,
                            'team_id' => null,
                            'assigned_by' => Auth::id(),
                            'assigned_date' => now()->toDateString(),
                            'status' => 'assigned',
                            'notes' => 'Auto-created via Material Assign (No Team) - Recursive',
                            'created_by' => Auth::id(),
                            'updated_by' => Auth::id(),
                        ]);
                     }
                }

                // Auto-create Material Issue (using same method as assign_team)
                // Pass specificRoomIds for filtering
                $this->autoCreateMaterialIssue($jobAssignSchedule, $specificRoomIds);

                if (! $this->revertMaterialAssignWithoutMaterial($job, $jobAssignSchedule, $stateBeforeAssign, $createdAssignSchedule)) {
                    $noMaterialJobs->put($job->id, $this->materialAssignNoMaterialLabel($job));
                    continue;
                }

                $successCount++;
            }

            if (!empty($specificRoomIds)) {
                $this->ensureMaterialAssignForSelectedRooms($specificRoomIds, $batchJobNumbers, $noMaterialJobs);
            }

            $noMaterialMessage = $noMaterialJobs->isNotEmpty()
                ? 'Tidak ada material yang terbentuk untuk: ' . $noMaterialJobs->unique()->implode('; ')
                    . '. Lengkapi produk rental tersebut di Master Rental, lalu ulangi Material Assign.'
                : '';

            DB::commit();

            if ($successCount === 0 && $noMaterialJobs->isNotEmpty()) {
                return response()->json([
                    'status' => 'error',
                    'message' => $noMaterialMessage,
                    'success' => false,
                ], 422);
            }

            return response()->json([
                'status' => 'success',
                'message' => "Berhasil memproses {$successCount} job. "
                    . ($skippedNoMaterialFlowCount > 0 ? "({$skippedNoMaterialFlowCount} job tanpa alur material dilewati karena tidak perlu material assign) " : "")
                    . ($skippedSuspendedCount > 0 ? "({$skippedSuspendedCount} job dilewati karena ruangannya di-SUSPEND dari kontrak atau di-HOLD karena Ganti Rental) " : "")
                    . ($skippedLockedRoomCount > 0 ? "({$skippedLockedRoomCount} room dilewati karena di-SUSPEND dari kontrak atau di-HOLD karena Ganti Rental) " : "")
                    . (($skippedCount - $skippedNoMaterialFlowCount - $skippedSuspendedCount) > 0 ? "(" . ($skippedCount - $skippedNoMaterialFlowCount - $skippedSuspendedCount) . " job dilewati karena status tidak sesuai) " : "")
                    . $noMaterialMessage,
                'success' => true
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error("Bulk Material Assign Error: " . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => 'Gagal memproses material assign: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Bulk Unassign Material
     * Revert status from 'assign_material' to 'new_job' and delete related material records
     */
    public function bulkUnassignMaterial(Request $request)
    {
        $request->validate([
            'ids' => 'nullable|array',
            'ids.*' => 'integer|exists:job_schedules,id',
            'room_ids' => 'nullable|array',
            'room_ids.*' => 'integer'
        ]);

        if (empty($request->ids) && empty($request->room_ids)) {
             return response()->json([
                'status' => 'error',
                'message' => 'Tidak ada data yang dipilih.'
            ], 422);
        }

        try {
            DB::beginTransaction();

            $successCount = 0;
            $skippedCount = 0;
            // Alasan skip dikumpulkan per job. Sebelumnya semua skip dilaporkan sebagai
            // "status bukan Material Assign/Material Prepare", padahal job yang materialnya
            // sudah di-issue juga ikut dilewati — pemakai melihat barisnya tetap MATERIAL
            // ASSIGN tanpa tahu sebabnya dan mengira aksinya gagal diam-diam.
            $skippedRemove = collect();
            $skippedStatus = collect();
            $skippedIssued = collect();

            // Job yang materialnya dilepas sebagian: ruangan yang dipilih sudah bersih,
            // tapi ruangan lain masih memakai job_number-nya.
            $partialCount = 0;
            $partialJobs = collect();

            // Determine target Job IDs. Unassign Material must stay checkbox-based;
            // one checked row must not expand to every sibling job in the same JA.
            $targetIds = collect();
            $roomIds = collect($request->room_ids ?? [])
                ->filter(fn ($roomId) => is_numeric($roomId))
                ->map(fn ($roomId) => (int) $roomId)
                ->filter(fn ($roomId) => $roomId > 0)
                ->unique()
                ->values();
            $roomNamesByJob = collect();

            if ($roomIds->isNotEmpty()) {
                // room_ids are JobScheduleRoom IDs - convert to Job IDs
                $selectedRooms = \App\Models\JobScheduleRoom::whereIn('id', $roomIds->all())
                    ->get(['id', 'job_schedule_id', 'room_name']);
                
                $targetIds = $selectedRooms->pluck('job_schedule_id')->unique()->values();
                $roomNamesByJob = $selectedRooms
                    ->groupBy('job_schedule_id')
                    ->map(fn ($rooms) => $rooms->pluck('room_name')->filter()->unique()->values());
            } else {
                $targetIds = collect($request->ids);
            }
            
            $targetIds = $targetIds->unique();

            foreach ($targetIds as $jobId) {
                $job = JobSchedule::find($jobId);
                
                if (!$job) continue;

                if ($this->isRemoveJobType($job->type)) {
                    $skippedCount++;
                    $skippedRemove->push($this->materialUnassignJobLabel($job));
                    continue;
                }

                // Only revert if material is still in assign/prepare stage.
                if (!in_array($job->status, ['assign_material', 'barang_dipersiapkan'], true)) {
                    $skippedCount++;
                    $skippedStatus->push($this->materialUnassignJobLabel($job));
                    continue;
                }

                // Delete related records: JobAssignMaterialIssue -> MaterialIssue -> JobAssignSchedule
                $assignSchedules = \App\Models\JobAssignSchedule::where('job_schedule_id', $job->id)
                    ->get();

                $materialIssueIds = \App\Models\JobAssignMaterialIssue::whereIn('job_assign_schedule_id', $assignSchedules->pluck('id'))
                    ->pluck('material_issue_id')
                    ->filter()
                    ->unique()
                    ->values();

                $materialIssueNumbers = \App\Models\MaterialIssue::whereIn('id', $materialIssueIds->all())
                    ->pluck('issue_number')
                    ->filter()
                    ->values();

                $blockedIssuing = \App\Models\InventoryIssuing::whereIn('reference_no', $materialIssueNumbers->all())
                    ->whereNotIn('status', $this->materialUnassignDeletableIssuingStatuses())
                    ->first();

                if ($blockedIssuing) {
                    $skippedCount++;
                    $skippedIssued->push($this->materialUnassignJobLabel($job)
                        . ' (' . $blockedIssuing->issuing_number . ' berstatus ' . $blockedIssuing->status . ')');
                    continue;
                }

                $selectedRoomNames = $roomNamesByJob->get($job->id, collect());

                foreach ($assignSchedules as $assign) {
                    // Find all material issues linked to this assignment
                    $jobAssignMaterials = \App\Models\JobAssignMaterialIssue::where('job_assign_schedule_id', $assign->id)->get();

                    foreach ($jobAssignMaterials as $jam) {
                        $mi = $jam->materialIssue;
                        if (!$mi) {
                            $jam->delete();
                            continue;
                        }

                        // Find linked InventoryIssuing
                        $invIssuing = \App\Models\InventoryIssuing::where('reference_no', $mi->issue_number)->first();

                        // Satu MaterialIssue dipakai BERSAMA oleh semua job saudara yang
                        // ber-job_number sama (lihat blok "MOM CONSOLIDATION" di
                        // autoCreateMaterialIssue()). Karena itu tiap keputusan di bawah
                        // dibatasi pada baris milik assign schedule ini saja.
                        //
                        // Versi lama membandingkan pilihan ruangan dengan SELURUH isi MI
                        // bersama itu, lalu hanya menghapus tautan JAMI kalau header MI-nya
                        // ikut habis. Pada satu JA berisi 4 ruangan (4 job saudara), tiga job
                        // pertama cuma kehilangan itemnya sementara tautannya tetap hidup -
                        // job_number dan status MATERIAL ASSIGN-nya tidak pernah direset, dan
                        // hanya job terakhir dalam loop yang benar-benar lepas.
                        $ownsStampedItems = $mi->items()
                            ->where('job_assign_schedule_id', $assign->id)
                            ->exists();

                        // Baris warisan bisa belum distempel job_assign_schedule_id; untuk
                        // mereka cakupannya terpaksa seluruh MI seperti perilaku lama.
                        $itemsInScope = fn () => $ownsStampedItems
                            ? $mi->items()->where('job_assign_schedule_id', $assign->id)
                            : $mi->items();

                        $roomNamesInScope = $itemsInScope()
                            ->pluck('room_name')
                            ->filter()
                            ->unique()
                            ->values();

                        $keptRoomNames = $selectedRoomNames->isEmpty()
                            ? collect()
                            : $roomNamesInScope->reject(fn ($roomName) => $selectedRoomNames->contains($roomName))->values();

                        if ($keptRoomNames->isEmpty()) {
                            // Seluruh bagian job ini dilepas.
                            $itemsInScope()->delete();

                            if ($roomNamesInScope->isNotEmpty() && $this->canDeleteInventoryIssuingForMaterialUnassign($invIssuing)) {
                                $invIssuing->items()->whereIn('room_name', $roomNamesInScope->all())->delete();
                            }

                            $jam->delete();
                        } else {
                            // Sebagian ruangan job ini masih dipakai - tautannya dipertahankan.
                            $droppedRoomNames = $roomNamesInScope->intersect($selectedRoomNames)->values();

                            if ($droppedRoomNames->isNotEmpty()) {
                                $itemsInScope()->whereIn('room_name', $droppedRoomNames->all())->delete();

                                if ($this->canDeleteInventoryIssuingForMaterialUnassign($invIssuing)) {
                                    $invIssuing->items()->whereIn('room_name', $droppedRoomNames->all())->delete();
                                }
                            }
                        }

                        // Header MI dan dokumen issuing-nya baru dibuang kalau sudah tidak
                        // ada job lain yang memakainya.
                        $mi->refresh();

                        if ($mi->items()->count() === 0) {
                            $this->deleteInventoryIssuingForMaterialUnassign($invIssuing);
                            $mi->delete();
                        } elseif ($this->canDeleteInventoryIssuingForMaterialUnassign($invIssuing) && $invIssuing->items()->count() === 0) {
                            $this->deleteInventoryIssuingForMaterialUnassign($invIssuing);
                        }
                    }

                    // Only delete JobAssignSchedule if no more material issues left for this job
                    $remainingIssues = \App\Models\JobAssignMaterialIssue::where('job_assign_schedule_id', $assign->id)->count();
                    if ($remainingIssues === 0) {
                        $assign->delete();
                    }
                }

                // Only Reset Job Schedule status if all material issues are gone
                // AND either no specific rooms or all rooms in job were unassigned
                $remainingJobIssues = \App\Models\JobAssignMaterialIssue::whereHas('jobAssignSchedule', function($q) use ($job) {
                    $q->where('job_schedule_id', $job->id);
                })->count();

                if ($remainingJobIssues === 0) {
                    $job->update([
                        'job_number' => null,
                        'status' => 'new_job',
                        'updated_by' => Auth::id()
                    ]);

                    $successCount++;
                } else {
                    // Materialnya masih tersisa untuk ruangan yang tidak dipilih, jadi job
                    // ini memang belum boleh kembali ke New Job. Dulu tetap dihitung sukses,
                    // sehingga pesan "Berhasil ... 4 job" muncul walau nomor IR-nya tidak
                    // hilang di 3 di antaranya.
                    $partialCount++;
                    $partialJobs->push($this->materialUnassignJobLabel($job));
                }
            }

            DB::commit();

            $skipReasons = [];

            if ($skippedRemove->isNotEmpty()) {
                $skipReasons[] = 'Job Remove/RF tidak memakai alur material: ' . $skippedRemove->implode(', ');
            }

            if ($skippedStatus->isNotEmpty()) {
                $skipReasons[] = 'Status bukan Material Assign/Material Prepare: ' . $skippedStatus->implode(', ');
            }

            if ($skippedIssued->isNotEmpty()) {
                $skipReasons[] = 'Materialnya sudah di-issue sehingga tidak bisa dibatalkan: ' . $skippedIssued->implode(', ');
            }

            if ($successCount === 0 && $partialCount === 0 && $skippedCount > 0) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Tidak ada job yang bisa di-unassign. ' . implode(' ', $skipReasons),
                    'success' => false
                ], 422);
            }

            return response()->json([
                'status' => 'success',
                'message' => "Berhasil membatalkan material assign untuk {$successCount} job. "
                    . ($partialCount > 0
                        ? "({$partialCount} job dilepas sebagian — ruangan lain masih memakai nomor jobnya: "
                            . $partialJobs->implode(', ') . ') '
                        : '')
                    . ($skippedCount > 0 ? "({$skippedCount} job dilewati — " . implode(' ', $skipReasons) . ')' : ''),
                'success' => true
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error("Bulk Unassign Material Error: " . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => 'Gagal membatalkan material assign: ' . $e->getMessage()
            ], 500);
        }
    }

    private function materialUnassignJobLabel(JobSchedule $job): string
    {
        return $job->job_number ?: ('Job #' . $job->id);
    }

    private function materialUnassignDeletableIssuingStatuses(): array
    {
        return ['pending', 'processed', 'draft'];
    }

    private function canDeleteInventoryIssuingForMaterialUnassign(?\App\Models\InventoryIssuing $inventoryIssuing): bool
    {
        return $inventoryIssuing
            && in_array((string) $inventoryIssuing->status, $this->materialUnassignDeletableIssuingStatuses(), true);
    }

    private function deleteInventoryIssuingForMaterialUnassign(?\App\Models\InventoryIssuing $inventoryIssuing): void
    {
        if (! $this->canDeleteInventoryIssuingForMaterialUnassign($inventoryIssuing)) {
            return;
        }

        $service = app(\App\Services\Warehouse\InventoryIssuingService::class);

        // Status processed/Ready has already posted stock out; rollback before deleting.
        $service->rollbackPostedStock($inventoryIssuing);

        \App\Models\InventoryReceiving::where('issuing_id', $inventoryIssuing->id)->delete();
        \App\Models\InventoryMovement::where('reference_no', $inventoryIssuing->issuing_number)
            ->where('reference_type', 'inventory_issuing')
            ->delete();

        $inventoryIssuing->items()->delete();
        $inventoryIssuing->delete();
    }


    // Alias for existing undoneJob if needed via API/Action
    public function unpostBA(Request $request, $id)
    {
         return $this->undoneJob($request, JobSchedule::findOrFail($id));
    }

    public function create()
    {
        $job_advices = \App\Models\JobAdvice::with(['customer', 'contract'])
            ->whereIn('status', ['approved', 'submitted'])
            ->orderBy('created_at', 'desc')
            ->get();
        $buildings = Building::orderBy('nama_gedung')->get();
        $contracts = Contract::with(['customer'])->orderBy('contract_number')->get();
        $rooms = \App\Models\MasterRoom::orderBy('room_name')->get();
        $technicians = User::where('is_active', true)->where('roles', 'technician')->orderBy('name')->get();

        return view('operational.job-schedules.create', compact('job_advices', 'buildings', 'contracts', 'rooms', 'technicians'));
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'job_advice_id' => 'required|exists:job_advices,id',
            'type' => 'required|in:install,service,maintenance,removal,trial',
            'building_id' => 'required|exists:buildings,id',
            'room_id' => 'nullable|exists:master_rooms,id',
            'schedule_date' => 'required|date',
            'expected_date' => 'nullable|date',
            'assigned_technician_id' => 'nullable|exists:users,id',
            'internal_notes' => 'nullable|string',
            'status' => 'required|in:scheduled,in_progress,completed,cancelled,pending',
            'period' => 'nullable|string|max:50',
            'reference_number' => 'nullable|string|max:50',
            'day' => 'nullable|string|max:50',
            'postal_code' => 'nullable|string|max:10',
            'district' => 'nullable|string|max:100',
            'sub_district' => 'nullable|string|max:100'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            // Get job advice details with rooms
            $jobAdvice = \App\Models\JobAdvice::with(['customer', 'contract', 'rooms.contractRoom.room'])->find($request->job_advice_id);
            
            if (!$jobAdvice) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Job advice not found'
                ], 404);
            }

            if ($dateMessage = $this->jobScheduleDateBeforeContractMessage($jobAdvice, $request->schedule_date)) {
                return response()->json([
                    'status' => 'error',
                    'message' => $dateMessage,
                    'errors' => ['schedule_date' => [$dateMessage]],
                ], 422);
            }

            // MOM13: Create ONE job schedule per contract/quotation (NOT per room)
            // All rooms are accessed via job_advice_id -> jobAdvice->rooms
            // This change allows:
            // - 1 quotation with 3 rooms = 1 install_free job schedule
            // - 1 contract with 3 rooms = 1 install job schedule + 1 service job schedule (per period)
            
            $baseJobNumber = JobSchedule::withTrashed()->count() + 1;
            $rooms = $jobAdvice->rooms;
            
            // Build room list for internal_notes
            $roomNames = $rooms->pluck('room_name')->filter()->toArray();
            $roomListNote = count($roomNames) > 0 
                ? "\n[Rooms: " . implode(', ', $roomNames) . "] (" . count($roomNames) . " rooms)"
                : '';
            
            // Normalize type: if Job Advice type is "install_free", use "install" for Job Schedule
            // (Job Schedule enum only allows: install, service, maintenance, removal, trial)
            // The display will show "Install Free" via JobSchedule->display_type accessor
            $jobScheduleType = $request->type;
            if (strtolower($jobAdvice->type ?? '') === 'install_free' && strtolower($request->type) === 'install') {
                $jobScheduleType = 'install'; // Keep as "install" for enum consistency
            }
            
            // Generate job number with shared document-number rules.
            $jobNumber = $this->generateJobNumber($jobScheduleType, $jobAdvice, $request->schedule_date);
            
            // MOM13: Get building for auto-fill location data
            $building = \App\Models\Building::with(['district', 'subdistrict'])->find($request->building_id);
            
            // Create SINGLE job schedule for all rooms
            $job_schedule = JobSchedule::create([
                'job_number' => $jobNumber,
                'type' => $jobScheduleType,
                'job_advice_id' => $request->job_advice_id,
                'building_id' => $request->building_id,
                'room_id' => $request->room_id, // Can be null - rooms accessed via job_advice_id
                'schedule_date' => $request->schedule_date,
                'expected_date' => $request->expected_date,
                'assigned_technician_id' => $request->assigned_technician_id,
                'internal_notes' => ($request->internal_notes ?? '') . $roomListNote,
                'status' => $request->status,
                'company_name' => $jobAdvice->customer->name ?? null,
                'contract_number' => $jobAdvice->contract->contract_number ?? null,
                'quotation_number' => $jobAdvice->quotation->quotation_number ?? null,
                'period' => $request->service_frequency ?? $request->period,
                'reference_number' => $request->reference_number ?? $jobAdvice->job_advice_number ?? null,
                'day' => $request->day,
                'postal_code' => $request->postal_code ?? $building?->kode_pos ?? $building?->postal_code ?? null,
                'district' => $request->district ?? $building?->district?->name ?? null,
                'sub_district' => $request->sub_district ?? $building?->subdistrict?->name ?? null,
                'service_frequency' => $request->service_frequency,
                'service_period_type' => $request->service_period_type ?? 'monthly',
                'created_by' => Auth::id(),
                'updated_by' => Auth::id()
            ]);

            // Calculate service interval if service frequency is provided
            if ($request->service_frequency) {
                $job_schedule->calculateServiceInterval();
            }
            
            $linkColumn = null;
            $installTypes = ['install', 'Install', 'Install Free', 'install_free'];
            if (in_array($request->type, $installTypes)) {
                $linkColumn = 'install_job_schedule_id';
            } elseif ($request->type === 'service') {
                $linkColumn = 'service_job_schedule_id';
            } elseif (in_array($request->type, ['remove', 'remove_free', 'remove free'])) {
                $linkColumn = 'remove_job_schedule_id';
            }

            $this->syncJobScheduleRoomsFromJobAdvice($job_schedule, $jobAdvice, $linkColumn);

            \Log::info("MOM13: Created 1 job schedule ({$jobScheduleType}) from Job Advice {$jobAdvice->job_advice_number} for " . count($roomNames) . " rooms");
            
            // MOM13: If this is an INSTALL job (not install_free), also create FIRST SERVICE at the same time
            // "service pertama itu di buat bersama dengan install"
            $firstServiceSchedule = null;
            $installTypes = ['install', 'Install'];
            $isInstallFree = strtolower($jobAdvice->type ?? '') === 'install_free';
            
            if (in_array($jobScheduleType, $installTypes) && !$isInstallFree) {
                $firstServiceSchedule = $this->createFirstServiceWithInstall($job_schedule, $jobAdvice, $request);
            }

            $response = [
                'status' => 'success',
                'message' => 'Job schedule created successfully for ' . count($roomNames) . ' room(s)',
                'data' => $job_schedule->load(['jobAdvice.customer', 'jobAdvice.rooms', 'building', 'room', 'assignedTechnician']),
                'count' => 1,
                'rooms_count' => count($roomNames)
            ];
            
            if ($firstServiceSchedule) {
                $response['message'] .= ' + First service job created';
                $response['first_service'] = $firstServiceSchedule->load(['jobAdvice.customer', 'building']);
                $response['count'] = 2;
            }
            
            return response()->json($response);
        } catch (\Exception $e) {
            \Log::error("Error creating job schedule: " . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => 'Error creating job schedule: ' . $e->getMessage()
            ], 500);
        }
    }

    public function show(JobSchedule $jobSchedule)
    {
        // STUDY CASE B1: Auto-create JobScheduleRoom if not exists (for backward compatibility)
        // Only if it doesn't have rooms AND it's a type that supports rooms (not manual/standalone without rooms)
        if ($jobSchedule->job_advice_id && $jobSchedule->jobScheduleRooms->isEmpty()) {
            $linkColumn = match (strtolower((string) $jobSchedule->type)) {
                'install', 'install_free', 'install free' => 'install_job_schedule_id',
                'service', 'service_first', 'service_routine', 'csr' => 'service_job_schedule_id',
                'remove', 'remove_free', 'remove free' => 'remove_job_schedule_id',
                default => null,
            };

            $this->syncJobScheduleRoomsFromJobAdvice($jobSchedule, $jobSchedule->jobAdvice, $linkColumn);
            // Reload job schedule to get newly created rooms
            $jobSchedule->refresh();
        }
        
        $jobSchedule->load([
            'jobAdvice.customer',
            'jobAdvice.contract.quotation', // Load quotation for quotation_number
            'jobAdvice.rooms.contractRoom.room.building', // Load rooms with building for rental & team tab
            'jobAdvice.rooms.quotationRoom.room.building', // Load quotation rooms with building
            'jobAdvice.rooms.rentalProduct', // Load rental product
            'building',
            'room',
            'assignedTechnician',
            'jobAssignSchedules.team',
            'jobAssignSchedules.jobAssignMaterialIssues.materialIssue.product', // Load material issues
            'jobAssignSchedules.jobAssignMaterialIssues.materialIssue.team',
            'jobAssignSchedules.jobAssignMaterialIssues.materialIssue.warehouse',
            'jobReports',
            'createdBy',
            'updatedBy',
            // STUDY CASE B1 & B2: Load job schedule rooms and their assignments
            'jobScheduleRooms.jobAdviceRoom.contractRoom.room.building',
            'jobScheduleRooms.jobAdviceRoom.quotationRoom.room.building',
            'jobScheduleRooms.jobAdviceRoom.rentalProduct',
            'jobScheduleRooms.rentals.jobAdviceRoom.rentalProduct',
            'jobScheduleRooms.jobAdviceRoom.jobAdvice', // MOM: Eager load JobAdvice for Change Rental check in accessor
            'jobScheduleRooms.roomAssignment.team',
            'jobScheduleRooms.roomAssignment.jobAssignSchedule.team',
            'jobScheduleRooms.materialReturn',
            'jobScheduleRooms.room'
        ]);
        
        // STUDY CASE B2: Get teams for per-room assignment dropdown.
        // QA 25 Nov 2026: hanya tim aktif, plus tim yang sudah ditugaskan di job ini supaya
        // pilihan lamanya tetap tampil.
        $assignedTeamIds = $jobSchedule->jobScheduleRooms
            ->map(fn ($room) => $room->roomAssignment?->team_id ?? $room->roomAssignment?->jobAssignSchedule?->team_id)
            ->filter()
            ->unique()
            ->values();
        $teams = \App\Models\Team::where(fn ($query) => $query->where('active_status', true)->orWhereIn('id', $assignedTeamIds))
            ->orderBy('team_name')
            ->get();
        
        // STUDY CASE B1: Get warehouses for material return
        $warehouses = \App\Models\Warehouse::where('is_active', true)
            ->orderBy('name')
            ->get();
        
        // STUDY CASE B1: Get material returns for this job schedule
        $materialReturns = \App\Models\MaterialReturn::where('job_schedule_id', $jobSchedule->id)
            ->with([
                'items.product',
                'warehouse',
                'team',
                'jobScheduleRoom',
                'approvedBy',
                'returnedBy',
                'createdBy',
                'inventoryTransfer:id,transfer_number,status,to_warehouse_id',
                'inventoryTransfer.toWarehouse:id,name'
            ])
            ->orderBy('created_at', 'desc')
            ->get();
        
        // MOM: Determine if we're in Job View mode and need to aggregate sibling Material Issues
        $viewMode = request()->get('view_mode', 'job');
        $siblingJobIds = [$jobSchedule->id];
        
        if ($viewMode === 'job' && $jobSchedule->job_advice_id) {
            // Once a job number exists, job detail must aggregate only the same visit/job number.
            // Falling back to JA/building/type grouping before assignment keeps unassigned jobs usable.
            $siblingsQuery = \App\Models\JobSchedule::where('job_advice_id', $jobSchedule->job_advice_id)
                ->where('building_id', $jobSchedule->building_id)
                ->where('type', $jobSchedule->type);

            if ($jobSchedule->job_number) {
                $siblingsQuery->where('job_number', $jobSchedule->job_number);
                $siblingJobIds = $siblingsQuery->pluck('id')->toArray();
            } else {
                // QA batch 4: saudara = kunjungan yang sama (JobSchedule::serviceVisitKey()).
                $jobSchedule->constrainToSameServiceVisit($siblingsQuery);

                $siblingJobIds = $siblingsQuery->get()
                    ->filter(fn ($sibling) => $sibling->isSameServiceVisitAs($jobSchedule))
                    ->pluck('id')
                    ->values()
                    ->toArray();
            }
        }
        
        // Get all material issues related to this job schedule (and siblings in Job View) via job assign schedules
        $materialIssues = \App\Models\MaterialIssue::whereHas('jobAssignMaterialIssues.jobAssignSchedule', function($q) use ($siblingJobIds) {
            $q->whereIn('job_schedule_id', $siblingJobIds);
        })->whereExists(function ($query) {
            $query->select(\DB::raw(1))
                ->from('inventory_issuings')
                ->whereColumn('inventory_issuings.reference_no', 'material_issues.issue_number')
                ->whereNull('inventory_issuings.deleted_at');
        })->with(['product.productType', 'team', 'warehouse'])->get();
        
        // Get material issue items (detailed breakdown) with product and packaging info
        $materialIssueItems = \App\Models\MaterialIssueItem::whereHas('materialIssue.jobAssignMaterialIssues.jobAssignSchedule', function($q) use ($siblingJobIds) {
            $q->whereIn('job_schedule_id', $siblingJobIds);
        })->whereHas('materialIssue', function ($materialIssueQuery) {
            $materialIssueQuery->whereExists(function ($query) {
                $query->select(\DB::raw(1))
                    ->from('inventory_issuings')
                    ->whereColumn('inventory_issuings.reference_no', 'material_issues.issue_number')
                    ->whereNull('inventory_issuings.deleted_at');
            });
        })->with([
            'materialIssue.team',
            'materialIssue.warehouse',
            'product.productType',
            'product.packagingSize'
        ])->get();

        $materialCompletionService = app(\App\Services\Operational\JobMaterialCompletionService::class);
        $materialIssueItems->each(function ($item) use ($materialCompletionService, $jobSchedule) {
            $item->effective_usage_status = $materialCompletionService->getEffectiveItemStatus($item, $jobSchedule);
        });

        $materialIssueNumbers = $materialIssueItems
            ->pluck('materialIssue.issue_number')
            ->filter()
            ->unique()
            ->values();

        $inventoryIssuingRelations = [
                    'items.product.productCategory',
                    'items.product.packagingSize',
                    'items.serialNumber',
                    'warehouse',
                    'team',
                ];
        if (\Illuminate\Support\Facades\Schema::hasTable('inventory_issuing_item_serials')) {
            $inventoryIssuingRelations[] = 'items.serialLinks.serialNumber';
        }

        $inventoryIssuings = $materialIssueNumbers->isNotEmpty()
            ? \App\Models\InventoryIssuing::whereIn('reference_no', $materialIssueNumbers->all())
                ->with($inventoryIssuingRelations)
                ->orderBy('id')
                ->get()
            : collect();

        $webIssuedMaterialRows = $inventoryIssuings
            ->flatMap(function ($issuing) {
                return $issuing->items->map(function ($item) use ($issuing) {
                    $linkedSerials = $item->relationLoaded('serialLinks')
                        ? $item->serialLinks->pluck('serialNumber')->filter()
                        : collect();
                    if ($linkedSerials->isEmpty() && $item->serialNumber) {
                        $linkedSerials = collect([$item->serialNumber]);
                    }

                    return [
                        'issuing_number' => $issuing->issuing_number ?? ('ISU-' . $issuing->id),
                        'reference_no' => $issuing->reference_no,
                        'issuing_status' => $issuing->status,
                        'product_category' => $item->product?->productCategory?->name,
                        'product_name' => $item->product?->name,
                        'package_size' => $item->product?->packagingSize?->name ?? $item->product?->packaging_size,
                        'quantity_requested' => $item->quantity_requested,
                        'quantity_issued' => $item->quantity_issued,
                        'quantity_received' => $item->quantity_received,
                        'serial_number' => $linkedSerials->pluck('serial_number')->filter()->unique()->implode(', '),
                        'warehouse' => $issuing->warehouse?->name,
                        'team' => $issuing->team?->team_code ?? $issuing->team?->team_name,
                    ];
                });
            })
            ->values();
        
        // Get serial numbers for materials in this job schedule
        // For remove job: Get serial numbers from Unit On Wall (units to be removed)
        // For other jobs: Get serial numbers from material issue items
        if (in_array(strtolower($jobSchedule->type), ['remove', 'remove_free', 'remove free'])) {
            // Remove job: Get serial numbers from Unit On Wall
            $jobAdvice = $jobSchedule->jobAdvice;
            if ($jobAdvice && $jobAdvice->customer_id) {
                $jobSchedule->loadMissing([
                    'jobScheduleRooms.rentals.jobAdviceRoom',
                    'jobScheduleRooms.jobAdviceRoom',
                ]);

                // Load job advice rooms for filtering
                $jobAdvice->load(['rooms.contractRoom', 'rooms.quotationRoom']);

                $assignedRoomIds = $jobSchedule->jobScheduleRooms
                    ->pluck('room_id')
                    ->filter()
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values();

                $assignedRentalIds = $jobSchedule->jobScheduleRooms
                    ->flatMap(function ($scheduleRoom) {
                        return $scheduleRoom->rentals
                            ->map(fn ($rentalLink) => $rentalLink->jobAdviceRoom?->rental_product_id)
                            ->push($scheduleRoom->jobAdviceRoom?->rental_product_id);
                    })
                    ->filter()
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values();

                $roomIds = $assignedRoomIds->isNotEmpty()
                    ? $assignedRoomIds->all()
                    : $jobAdvice->rooms->map(function($jr) {
                    if ($jr->room_id) return $jr->room_id;
                    if ($jr->contractRoom) return $jr->contractRoom->room_id;
                    if ($jr->quotationRoom) return $jr->quotationRoom->room_id;
                    return null;
                    })->filter()->unique()->toArray();
                
                // MOM: Also filter by rental_id to ensure we only target the specific items for this job
                // This prevents showing other units in the same room that are not part of this removal
                $rentalIds = $assignedRentalIds->all();
                
                // Build query for Unit On Wall
                $unitOnWallQuery = \App\Models\UnitOnWall::where('customer_id', $jobAdvice->customer_id)
                    ->where('building_id', $jobSchedule->building_id);
                
                $activeUnitOnWallStatuses = ['active', 'installed', 'on_wall', 'on wall', 'onwall'];

                // MOM: If job is already done, we must include 'removed' status units 
                // because the auto-remove process has already run.
                if (in_array(strtolower($jobSchedule->status), ['completed', 'done_job', 'done job'])) {
                    $unitOnWallQuery->whereIn('status', array_merge($activeUnitOnWallStatuses, ['removed']));
                } else {
                    $unitOnWallQuery->whereIn('status', $activeUnitOnWallStatuses);
                }
                
                // Filter by rooms if available
                if (!empty($roomIds)) {
                    $unitOnWallQuery->whereIn('room_id', $roomIds);
                }
                
                // Filter by rental_ids if available
                if (!empty($rentalIds)) {
                    $unitOnWallQuery->whereIn('rental_id', $rentalIds);
                }

                $renewalSourceContract = $this->resolveRenewalSourceContractForJobAdvice($jobAdvice);
                $installJobSns = $this->getInstalledSerialNumberIdsForRemoveJob($jobSchedule, $jobAdvice, $renewalSourceContract);

                // One room can hold units from several contracts at the same time - same
                // customer, same building, even the same rental. QA room "Ruang 1" (room 460)
                // carried 8 active units across contracts SBY-CA/26-08/0007..0010, all on
                // rental_id 4, so a Remove job for a 2-unit contract listed all 8.
                $removeJobContractIds = $this->removeJobContractIds($jobAdvice, $renewalSourceContract);
                $this->scopeUnitOnWallsToContracts($unitOnWallQuery, $removeJobContractIds);

                // MOM: Strict Install-Remove Mirroring
                // If we found specific SNs that were installed via the related install job in this JA, 
                // we should ONLY show those SNs for the remove job. This prevents "stray" SNs from other
                // jobs in the same room from appearing.
                if (!empty($installJobSns)) {
                    $displayUnitStatuses = in_array(strtolower($jobSchedule->status), ['completed', 'done_job', 'done job'])
                        ? array_merge($activeUnitOnWallStatuses, ['removed'])
                        : $activeUnitOnWallStatuses;

                    $mirroredUnitsQuery = \App\Models\UnitOnWall::whereIn('serial_number_id', $installJobSns)
                        ->where('customer_id', $jobAdvice->customer_id)
                        ->where('building_id', $jobSchedule->building_id)
                        ->whereIn('status', $displayUnitStatuses)
                        ->when(!empty($roomIds), fn ($query) => $query->whereIn('room_id', $roomIds))
                        ->when(!empty($rentalIds), fn ($query) => $query->whereIn('rental_id', $rentalIds));

                    $this->scopeUnitOnWallsToContracts($mirroredUnitsQuery, $removeJobContractIds);

                    $unitOnWalls = $mirroredUnitsQuery
                        ->with(['serialNumber.masterProduct.productType', 'serialNumber.warehouse'])
                        ->get();
                    
                    \Log::info("Job {$jobSchedule->job_number}: Filtered UnitOnWall by " . count($installJobSns) . " SNs from related Install Job.");
                } elseif ($renewalSourceContract) {
                    $unitOnWalls = collect();

                    \Log::warning("Job {$jobSchedule->job_number}: Renewal source contract {$renewalSourceContract->contract_number} has no installed SNs available for Remove.");
                } else {
                    // Fallback to room-based if no install job found (e.g. manually created remove job)
                    $unitOnWalls = $unitOnWallQuery
                        ->whereNotNull('serial_number_id')
                        ->with(['serialNumber.masterProduct.productType', 'serialNumber.warehouse'])
                        ->get();
                    
                    \Log::info("Job {$jobSchedule->job_number}: No related Install Job SNs found. Falling back to room-based UnitOnWall query.");
                }
                
                // Extract serial numbers from unit on walls
                $serialNumbers = $unitOnWalls->map(function($unit) {
                    return $unit->serialNumber;
                })->filter(); // Remove null values
                
                // If no serial_number_id found, try using serial_number string field directly
                if ($serialNumbers->isEmpty() && !$renewalSourceContract) {
                    $unitOnWallsDirect = $unitOnWallQuery
                        ->whereNotNull('serial_number')
                        ->get();
                    
                    // Try to find serial numbers by serial_number string
                    $serialNumberStrings = $unitOnWallsDirect->pluck('serial_number')->filter()->unique()->toArray();
                    if (!empty($serialNumberStrings)) {
                        $serialNumbers = \App\Models\SerialNumber::whereIn('serial_number', $serialNumberStrings)
                            ->with(['masterProduct.productType', 'warehouse'])
                            ->get();
                    }
                }
            } else {
                $serialNumbers = collect(); // Empty collection if no customer
            }
        } else {
            // Other jobs: Get serial numbers from inventory_issuing_items that were registered during material check via apps
            // Only show serial numbers that were actually scanned/registered during material verification.
            // Batch/refill products (non-unique serial, qty > 1) only ever keep ONE representative
            // pointer on serial_number_id/serialLinks (see InventoryIssuingItem::requiredSerialCount) --
            // the real per-unit rows actually allocated to this job are resolved dynamically by
            // InventoryIssuingService, the same way moveSerialNumbersToCustomerForItems does at
            // Done Job time. Reading item->serialNumber directly here would show that stale
            // pointer's current status instead of the truth (e.g. a batch code stuck showing
            // "Ready" even though this job's actual units are correctly "In Use").
            $materialIssueNumbers = $materialIssues->pluck('issue_number')->toArray();

            $issuedItemRelations = ['product', 'serialNumber'];
            if (\Illuminate\Support\Facades\Schema::hasTable('inventory_issuing_item_serials')) {
                $issuedItemRelations[] = 'serialLinks.serialNumber';
            }

            $issuedItems = \App\Models\InventoryIssuingItem::whereHas('inventoryIssuing', function($q) use ($materialIssueNumbers) {
                    $q->whereIn('reference_no', $materialIssueNumbers)
                        ->whereIn('status', ['processed', 'received', 'sent']);
                })
                ->with($issuedItemRelations)
                ->get();

            $serialNumbers = app(\App\Services\Warehouse\InventoryIssuingService::class)
                ->resolveAllocatedSerialNumbersForItems($issuedItems)
                ->filter(fn ($serialNumber) => !empty($serialNumber->serial_number))
                ->values();

            $serialNumbers->each->loadMissing(['masterProduct.productType', 'warehouse']);
            
            // If no serial numbers found via inventory_issuing_items, return empty collection
            // This ensures we only show serial numbers that were registered during material check
            if ($serialNumbers->isEmpty()) {
                $serialNumbers = collect();
            }
        }

        // Swap Unit (Ganti Unit via APK) records its own Inventory Issuing per job_number
        // (JobScheduleController::queueSwappedUnitIssuing()), separate from the Material
        // Assign-driven MaterialIssue flow above: status 'issued', reference_no = job_number
        // rather than a MaterialIssue issue_number. The branches above never match those, so
        // a swapped-in unit was invisible here even after the Inventory Issuing record itself
        // existed.
        $serialNumbers = collect($serialNumbers)->concat($this->resolveSwapIssuedSerialNumbersForJob($jobSchedule));

        // Tim 8 Des 2026 (BTM-IR/26-12/0001): unit di dinding yang discan teknisi saat Job Check /
        // Service tidak keluar dari gudang, jadi dulu hanya tampil di Device Details.
        $scannedUnits = \DB::table('job_schedule_units')
            ->whereIn('job_schedule_id', $siblingJobIds)
            ->get(['unit_on_wall_id', 'mac']);
        $scannedUnitOnWallIds = $scannedUnits->pluck('unit_on_wall_id')->filter();
        if ($scannedUnitOnWallIds->isNotEmpty()) {
            $serialNumbers = $serialNumbers->concat(
                \App\Models\UnitOnWall::whereIn('id', $scannedUnitOnWallIds)
                    ->with(['serialNumber.masterProduct.productType', 'serialNumber.warehouse'])
                    ->get()
                    ->pluck('serialNumber')
            );
        }
        // QA 11 Des 2026 (MARS-CSR/27-01/0001): scan SN unit di job CSR tersimpan tanpa
        // unit_on_wall_id (APK hanya mengirimnya bila validasi menemukan UoW), jadi cari juga
        // lewat SN yang discan - sama seperti unitOnWallIdsRecordedByRemoveJob().
        $scannedSerials = $scannedUnits->whereNull('unit_on_wall_id')->pluck('mac')
            ->map(fn ($mac) => trim((string) $mac))->filter()->unique()->values();
        if ($scannedSerials->isNotEmpty()) {
            $serialNumbers = $serialNumbers->concat(
                \App\Models\SerialNumber::whereIn('serial_number', $scannedSerials)
                    ->with(['masterProduct.productType', 'warehouse'])
                    ->get()
            );
        }

        $serialNumbers = collect($serialNumbers)
            ->filter()
            ->unique(fn ($serialNumber) => trim((string) $serialNumber->serial_number) ?: $serialNumber->id)
            ->values();
        
        // Get team location history for this job schedule (and siblings in Job View)
        $teamLocations = \App\Models\JobTeamLocation::whereIn('job_schedule_id', $siblingJobIds)
            ->with(['user', 'team'])
            ->orderBy('recorded_at', 'desc')
            ->get();
        
        // Get photos for this job schedule from JobPhoto table (and siblings in Job View)
        $jobPhotos = \App\Models\JobPhoto::whereIn('job_schedule_id', $siblingJobIds)
            ->with(['uploadedBy'])
            ->orderBy('created_at', 'desc')
            ->get();
        
        // Debug logging
        // Also get photos from JobReport (for backward compatibility and verification photos)
        $jobReports = \App\Models\JobReport::whereIn('job_schedule_id', $siblingJobIds)
            ->where(function ($query) {
                $query->whereNotNull('photos')
                    ->orWhereNotNull('photo_pic')
                    ->orWhereNotNull('signature_file');
            })
            ->get();
        
        // Buat lookup: job_schedule_id -> room_name (dari sibling JS yang memiliki report ini)
        // Dipakai untuk melabeli PIC Photo & Digital Signature dengan room yang benar
        $jsRoomNameMap = [];
        foreach ($siblingJobIds as $sibJsId) {
            $sibJsr = \App\Models\JobScheduleRoom::where('job_schedule_id', $sibJsId)->first();
            if ($sibJsr) {
                $jsRoomNameMap[$sibJsId] = $sibJsr->room_name;
            }
        }

        // Merge photos from JobReport into JobPhotos collection
        foreach ($jobReports as $report) {
            // Dapatkan room name berdasarkan job_schedule_id report
            $reportRoomName = $jsRoomNameMap[$report->job_schedule_id] ?? null;
            $roomSuffix = $reportRoomName ? ' - Room: ' . $reportRoomName : '';

            $photos = is_array($report->photos) ? $report->photos : json_decode($report->photos, true);
            if (is_array($photos)) {
                foreach ($photos as $photoPath) {
                    // Check if photo already exists in JobPhoto
                    $exists = $jobPhotos->contains(function($photo) use ($photoPath) {
                        return $photo->photo_path === $photoPath;
                    });
                    
                    if (!$exists) {
                        $createdAt = $report->completed_at ?? $report->created_at;
                        if ($createdAt && is_string($createdAt)) {
                            $createdAt = \Carbon\Carbon::parse($createdAt);
                        }
                        $jobPhotos->push(new \App\Models\JobPhoto([
                            'job_schedule_id' => $report->job_schedule_id,
                            'photo_path' => $photoPath,
                            'photo_type' => 'Work Photo',
                            'description' => 'Foto dari Job Report' . $roomSuffix,
                            'uploaded_by' => $report->technician_id,
                            'created_at' => $createdAt ?? now(),
                        ]));
                    }
                }
            }
            
            // Add PIC photo from JobReport
            if ($report->photo_pic) {
                $exists = $jobPhotos->contains(function($photo) use ($report) {
                    return $photo->photo_path === $report->photo_pic;
                });
                
                if (!$exists) {
                    $createdAt = $report->completed_at ?? $report->created_at;
                    if ($createdAt && is_string($createdAt)) {
                        $createdAt = \Carbon\Carbon::parse($createdAt);
                    }
                    $jobPhotos->push(new \App\Models\JobPhoto([
                        'job_schedule_id' => $report->job_schedule_id,
                        'job_schedule_room_id' => \App\Models\JobScheduleRoom::where('job_schedule_id', $report->job_schedule_id)
                            ->where('status', \App\Models\JobScheduleRoom::STATUS_COMPLETED)
                            ->orderByDesc('completed_at')
                            ->orderByDesc('updated_at')
                            ->value('id'),
                        'photo_path' => $report->photo_pic,
                        'photo_type' => 'PIC Photo',
                        'description' => 'PIC Photo' . $roomSuffix, // Sertakan room name agar view bisa identifikasi room
                        'uploaded_by' => $report->technician_id,
                        'created_at' => $createdAt ?? now(),
                    ]));
                }
            }
            
            // Add signature from JobReport
            if ($report->signature_file) {
                $exists = $jobPhotos->contains(function($photo) use ($report) {
                    return $photo->photo_path === $report->signature_file;
                });
                
                if (!$exists) {
                    $createdAt = $report->signature_at ?? $report->completed_at ?? $report->created_at;
                    if ($createdAt && is_string($createdAt)) {
                        $createdAt = \Carbon\Carbon::parse($createdAt);
                    }
                    $jobPhotos->push(new \App\Models\JobPhoto([
                        'job_schedule_id' => $report->job_schedule_id,
                        'job_schedule_room_id' => \App\Models\JobScheduleRoom::where('job_schedule_id', $report->job_schedule_id)
                            ->where('status', \App\Models\JobScheduleRoom::STATUS_COMPLETED)
                            ->orderByDesc('completed_at')
                            ->orderByDesc('updated_at')
                            ->value('id'),
                        'photo_path' => $report->signature_file,
                        'photo_type' => 'Digital Signature',
                        'description' => 'Digital Signature' . $roomSuffix, // Sertakan room name agar view bisa identifikasi room
                        'uploaded_by' => $report->technician_id,
                        'created_at' => $createdAt ?? now(),
                    ]));
                }
            }
        }
        
        // Sort by created_at descending
        $jobPhotos = $jobPhotos->sortByDesc(function($photo) {
            return $photo->created_at ?? now();
        })->values();

        // For slow/retried mobile uploads, keep one active evidence snapshot
        // per job room and photo type. Older files may remain in storage, but
        // the main Photos tab should not stack duplicate proof rows.
        $latestSnapshotKeys = [];
        $jobPhotos = $jobPhotos->filter(function ($photo) use (&$latestSnapshotKeys) {
            if (!in_array($photo->photo_type, ['Before Work', 'After Work', 'PIC Photo', 'Digital Signature'])) {
                return true;
            }

            $snapshotKey = implode('|', [
                $photo->photo_type,
                $photo->job_schedule_room_id ?: 'js-' . ($photo->job_schedule_id ?? '0'),
                // Multi-unit rooms (rental qty > 1) keep one Before/After snapshot
                // PER SCANNED UNIT — without this, a second unit's photo looked
                // like a "retry" of the first unit's and got filtered out here.
                $photo->job_schedule_unit_id ?: '0',
            ]);

            // Tim 15 Des 2026: APK bisa kirim beberapa foto Before/After sekaligus - semua foto
            // kiriman terakhir tampil. shortcut: "satu kiriman" = <= 2 menit dari foto terbaru;
            // retry lebih cepat dari itu ikut tampil (completeRoom sudah menghapus set lama).
            $createdAt = $photo->created_at ? \Carbon\Carbon::parse($photo->created_at) : null;
            if (isset($latestSnapshotKeys[$snapshotKey])) {
                $latest = $latestSnapshotKeys[$snapshotKey];

                return $latest instanceof \Carbon\Carbon && $createdAt && $latest->diffInSeconds($createdAt, true) <= 120;
            }

            $latestSnapshotKeys[$snapshotKey] = $createdAt ?: true;

            return true;
        })->values();
        
        // Return JSON for AJAX requests
        if (request()->ajax() || request()->expectsJson() || request()->header('Accept') === 'application/json') {
            // Format schedule_date to ensure it's a string
            $jobScheduleData = $jobSchedule->toArray();
            if (isset($jobScheduleData['schedule_date']) && $jobScheduleData['schedule_date']) {
                $jobScheduleData['schedule_date'] = $jobSchedule->schedule_date ? $jobSchedule->schedule_date->format('Y-m-d') : null;
            }
            
            return response()->json([
                'status' => 'success',
                'data' => $jobScheduleData
            ]);
        }
        
        // Keep detail tabs scoped to the same visit. Before assignment, each period is a
        // separate visit even though its job number is still null. After assignment, rooms
        // sharing the same job number remain grouped through $siblingJobIds.
        $query = $this->relatedJobScheduleRoomsQuery($siblingJobIds);

        // MOM: Apply filtering based on view mode parameters
        $viewMode = request('view_mode', 'job');
        $filterRoomId = request('room_id');
        $filterBuildingId = request('building_id');

        if ($viewMode === 'room' && $filterRoomId) {
            // Room Mode: Only show the specific room
            $query->where('room_id', $filterRoomId);
        } elseif ($filterBuildingId) {
            // Job Mode with specific building (though usually job schedule is already per building)
            // Ensure we only show rooms for this building (via MasterRoom relationship)
            $query->whereHas('room', function($q) use ($filterBuildingId) {
                $q->where('building_id', $filterBuildingId);
            });
        }
        
        $relatedJobScheduleRooms = $query->with([
            'jobSchedule',
            'jobAdviceRoom.contractRoom.room.building',
            'jobAdviceRoom.quotationRoom.room.building',
            'jobAdviceRoom.rentalProduct',
            'rentals.jobAdviceRoom.rentalProduct',
            'roomAssignment.team',
            'roomAssignment.jobAssignSchedule.team',
            'materialReturn',
            'room'
        ])
        ->get();

        $relatedJobScheduleRooms = $this->deduplicateRelatedJobScheduleRooms($relatedJobScheduleRooms);

        if ($relatedJobScheduleRooms->isEmpty()) {
            $relatedJobScheduleRooms = $this->buildFallbackRentalTeamRows($jobSchedule);
        }

        // A visit is split across sibling job schedules that share one job number, but the
        // technician taps "Mulai Kerja" once - so only the schedule that was open at that
        // moment gets started_at, and every other room in the same visit renders blank.
        $visitStart = $this->resolveVisitStart($siblingJobIds, $teamLocations);

        // [MOM] Aggregate BA Files for all related sibling jobs to ensure they all show up in Job View
        // Catatan klien #11: BA per JOB (nomor job). Selain saudara kunjungan di Job View,
        // ikutkan semua job_schedule dengan nomor job + type yang sama (juga di Room View),
        // karena BA satu job bisa tersimpan di job_schedule ruangan mana pun.
        $baJobScheduleIds = array_values(array_unique(array_merge(
            array_map('intval', $siblingJobIds),
            \App\Models\JobScheduleBaFile::jobScheduleIdsSharingBa($jobSchedule)
        )));
        $baFiles = \App\Models\JobScheduleBaFile::whereIn('job_schedule_id', $baJobScheduleIds)
            ->with(['uploader', 'jobSchedule:id,job_number,type'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        // [FIX Masalah 1 & 3] Ambil semua JobReport dari sibling JS, di-index by job_schedule_id
        // Digunakan oleh Basic Info untuk menampilkan PIC Photo & TTD per room (multi-room job)
        $allJobReportsPerJS = \App\Models\JobReport::whereIn('job_schedule_id', $siblingJobIds)
            ->get()
            ->keyBy('job_schedule_id');

        // [VALIDASI INVOICE] Check if job has an active invoice (Contract-based)
        $hasActiveInvoice = $this->hasActiveInvoice($jobSchedule);

        // [UNIT DETAILS] Fetch unit technical details from job_schedule_units and job_reports
        $unitDetailsFromUnits = \DB::table('job_schedule_units')
            ->whereIn('job_schedule_id', $siblingJobIds)
            ->get();

        $unitDetailsFromReports = \DB::table('job_reports')
            ->whereIn('job_schedule_id', $siblingJobIds)
            ->get();

        // Merge logic: Prioritize job_schedule_units, fallback to job_reports
        $mergedDetails = collect();
        $processedMacs = [];
        $processedReportIds = [];

        // [ROOM NAME] job_schedule_units has no room_name column of its own; resolve it
        // from job_advice_room_id so the Device Details tab doesn't show a blank "-".
        $unitJobAdviceRoomIds = $unitDetailsFromUnits->pluck('job_advice_room_id')->filter()->unique()->values();
        $unitJobAdviceRoomNames = $unitJobAdviceRoomIds->isEmpty()
            ? collect()
            : \App\Models\JobAdviceRoom::withTrashed()->whereIn('id', $unitJobAdviceRoomIds)->pluck('room_name', 'id');

        // 1. Process from job_schedule_units (Record scanned by technician)
        foreach ($unitDetailsFromUnits as $unit) {
            $snapshot = $unit->device_snapshot ? (json_decode($unit->device_snapshot, true) ?: []) : [];
            $unit->snapshot = is_array($snapshot) ? $snapshot : [];
            $unit->room_name = $unit->job_advice_room_id
                ? ($unitJobAdviceRoomNames[$unit->job_advice_room_id] ?? '-')
                : '-';
            $mergedDetails->push($unit);
            if ($unit->mac) $processedMacs[] = $unit->mac;
        }

        // 2. Process from job_reports (Record at verification step)
        $processedVisitReportKeys = [];
        foreach ($unitDetailsFromReports as $report) {
            // Check if this report's mac is already processed via job_schedule_units
            $macAlreadyProcessed = $report->unit_mac_address && in_array($report->unit_mac_address, $processedMacs);

            // Item 21: laporan kunjungan disalin ke ruangan saudara. Salinan tanpa data unit
            // jangan menambah baris "NO MAC" kedua dan seterusnya.
            if (!$macAlreadyProcessed && !$report->unit_mac_address && empty($report->device_snapshot)
                && ($report->signature_file || $report->photo_pic)) {
                $visitReportKey = $report->signature_file . '|' . $report->photo_pic . '|' . $report->pic_name;
                $macAlreadyProcessed = in_array($visitReportKey, $processedVisitReportKeys, true);
                $processedVisitReportKeys[] = $visitReportKey;
            }

            if (!$macAlreadyProcessed) {
                // Determine room name
                $roomName = '-';
                
                // Fallback to JobScheduleRoom since JobReport doesn't have a direct room link
                $jsr = \App\Models\JobScheduleRoom::where('job_schedule_id', $report->job_schedule_id)->first();
                $roomName = $jsr ? ($jsr->room_name ?? ($jsr->jobAdviceRoom?->room_name ?? '-')) : '-';

                // Prepare snapshot from JobReport columns or JSON
                $snapshot = $report->device_snapshot ? (json_decode($report->device_snapshot, true) ?: []) : [];
                if (!is_array($snapshot)) {
                    $snapshot = [
                        'liquidLevel' => $report->device_liquid_level,
                        'fanLevel' => $report->device_fan_level,
                        'status' => $report->device_online_status,
                    ];
                }

                $mergedDetails->push((object)[
                    'room_name' => $roomName,
                    'mac' => $report->unit_mac_address ?: '-',
                    'unit_serial_number' => $report->unit_serial_number ?: '-',
                    'device_type' => $report->job_type ?: 'Unknown',
                    'device_name' => null,
                    'snapshot' => $snapshot,
                    'scanned_at' => $report->completed_at ?? $report->created_at,
                    'notes' => $report->notes,
                    'source' => 'JobReport'
                ]);
                
                if ($report->unit_mac_address) {
                    $processedMacs[] = $report->unit_mac_address;
                }
            }
        }

        $unitDetails = $mergedDetails;

        $mobileSyncLogs = \App\Models\MobileSyncLog::whereIn('job_schedule_id', $siblingJobIds)
            ->with(['user', 'jobScheduleRoom'])
            ->orderByDesc('server_received_at')
            ->orderByDesc('created_at')
            ->limit(50)
            ->get();

        // Fallback lookup for Quotation No hyperlink when there's no contract-linked quotation
        // (e.g. Install Free / Remove Free jobs, which store quotation_number directly without a contract)
        $jobScheduleQuotationFallback = null;
        if (! $jobSchedule->jobAdvice?->contract?->quotation && $jobSchedule->quotation_number) {
            // QA 25 Nov 2026: Install Free dari SQ revisi harus membuka revisi yang dipakai job
            // (quotation milik Job Advice-nya), bukan SQ awal (revisi 0). Tanpa Job Advice ber-SQ:
            // revisi approved terbaru, baru revisi terbaru apa pun.
            $jobAdviceQuotation = $jobSchedule->jobAdvice?->quotation;
            $jobScheduleQuotationFallback = $jobAdviceQuotation && $jobAdviceQuotation->quotation_number === $jobSchedule->quotation_number
                ? $jobAdviceQuotation
                : (\App\Models\Quotation::where('quotation_number', $jobSchedule->quotation_number)
                    ->orderByRaw("CASE WHEN status = 'approved' THEN 0 ELSE 1 END")
                    ->orderByDesc('revision_number')
                    ->first());
        }

        $suspensionBadge = app(\App\Services\Operational\ContractRoomSuspensionService::class)->jobSuspensionBadge($jobSchedule);
        $changeRentalHoldBadge = app(\App\Services\Operational\ChangeRentalHoldService::class)->jobHoldBadge($jobSchedule);
        $savedPic = app(\App\Services\Operational\JobWebCompletionService::class)->savedVisitPic($jobSchedule);

        return view('operational.job-schedules.show', compact(
            'jobSchedule',
            'savedPic',
            'suspensionBadge',
            'changeRentalHoldBadge',
            'jobScheduleQuotationFallback',
            'materialIssues',
            'materialIssueItems',
            'serialNumbers', 
            'teamLocations', 
            'jobPhotos', 
            'teams', 
            'warehouses', 
            'materialReturns',
            'baFiles',
            'relatedJobScheduleRooms',
            'visitStart',
            'viewMode',
            'filterRoomId',
            'filterBuildingId',
            'hasActiveInvoice',
            'allJobReportsPerJS',
            'unitDetails',
            'mobileSyncLogs',
            'inventoryIssuings',
            'webIssuedMaterialRows'
        ));
    }

    /**
     * Earliest recorded start of the whole visit, used when a room's own schedule has none.
     *
     * Resolved once per page instead of per row: the Rental & Team tab can list a dozen
     * rooms, and the location lookup used to run two extra queries for each of them.
     */
    private function resolveVisitStart(array $siblingJobIds, $teamLocations): array
    {
        $schedule = \App\Models\JobSchedule::whereIn('id', $siblingJobIds)
            ->whereNotNull('started_at')
            ->orderBy('started_at')
            ->first(['id', 'started_at', 'latitude', 'longitude']);

        $latitude = $schedule?->latitude;
        $longitude = $schedule?->longitude;

        if (!$latitude || !$longitude) {
            $location = collect($teamLocations)
                ->filter(fn ($row) => $row->action === 'arrived' || str_contains((string) $row->action, 'start'))
                ->filter(fn ($row) => $row->latitude && $row->longitude)
                ->sortBy('recorded_at')
                ->first();

            $latitude = $location?->latitude;
            $longitude = $location?->longitude;
        }

        return [
            'started_at' => $schedule?->started_at,
            'latitude' => $latitude,
            'longitude' => $longitude,
        ];
    }

    private function relatedJobScheduleRoomsQuery(array $siblingJobIds): \Illuminate\Database\Eloquent\Builder
    {
        return \App\Models\JobScheduleRoom::query()
            ->whereIn('job_schedule_id', array_values(array_unique(array_map('intval', $siblingJobIds))));
    }

    private function canUseJobScheduleActions(?User $user): bool
    {
        if (!$user) {
            return false;
        }

        if ($user->hasPermission('operational.job-schedules.update')) {
            return true;
        }

        if ($user->hasRole('Admin') || $user->hasRole('super_admin') || $user->hasManagementBypassRole()) {
            return true;
        }

        $userRole = $user->roles()->first();
        if ($userRole) {
            $roleName = strtolower((string) $userRole->name);
            if (str_contains($roleName, 'admin') || str_contains($roleName, 'super_admin') || str_starts_with($roleName, 'management')) {
                return true;
            }
        }

        $rolesColumn = $user->getAttributes()['roles'] ?? null;
        if ($rolesColumn && is_string($rolesColumn)) {
            $roleNameLower = strtolower($rolesColumn);
            $decoded = json_decode($rolesColumn, true);

            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $firstRole = $decoded[0]['name'] ?? $decoded['name'] ?? null;
                if ($firstRole) {
                    $roleNameLower = strtolower((string) $firstRole);
                }
            }

            if (str_contains($roleNameLower, 'admin') || str_contains($roleNameLower, 'super_admin') || str_starts_with($roleNameLower, 'management')) {
                return true;
            }
        }

        return false;
    }

    private function deduplicateRelatedJobScheduleRooms(\Illuminate\Support\Collection $rooms): \Illuminate\Support\Collection
    {
        return $rooms
            ->unique(fn ($room) => $this->buildRelatedJobScheduleRoomKey($room))
            ->values();
    }

    private function buildRelatedJobScheduleRoomKey(\App\Models\JobScheduleRoom $room): string
    {
        $job = $room->jobSchedule;
        $physicalRoomId = $room->room_id
            ?? $room->jobAdviceRoom?->contractRoom?->room_id
            ?? $room->jobAdviceRoom?->quotationRoom?->room_id;

        $roomKey = $physicalRoomId
            ? 'room:' . (int) $physicalRoomId
            : 'name:' . strtolower(trim((string) ($room->room_name ?? $room->jobAdviceRoom?->room_name ?? '-')));

        $rentalProductIds = $room->rentals
            ->map(fn ($rentalLink) => $rentalLink->jobAdviceRoom?->rental_product_id)
            ->push($room->jobAdviceRoom?->rental_product_id)
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->sort()
            ->values();

        $jobAdviceRoomIds = $room->rentals
            ->pluck('job_advice_room_id')
            ->push($room->job_advice_room_id)
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->sort()
            ->values();

        $rentalKey = $rentalProductIds->isNotEmpty()
            ? 'products:' . $rentalProductIds->implode(',')
            : 'ja-rooms:' . $jobAdviceRoomIds->implode(',');

        return implode('|', [
            $job?->job_advice_id ?? 'no-ja',
            $job?->building_id ?? 'no-building',
            strtolower(trim((string) ($job?->type ?? 'no-type'))),
            $job?->period ?? 'no-period',
            $roomKey,
            $rentalKey,
        ]);
    }

    public function edit(JobSchedule $jobSchedule)
    {
        $jobSchedule->load(['jobAdvice.customer', 'building', 'room', 'assignedTechnician']);
        
        $job_advices = \App\Models\JobAdvice::with(['customer', 'contract'])
            ->where('status', 'approved')
            ->orderBy('created_at', 'desc')
            ->get();
        $buildings = Building::orderBy('nama_gedung')->get();
        $rooms = \App\Models\MasterRoom::orderBy('room_name')->get();
        $technicians = User::where('is_active', true)->where('roles', 'technician')->orderBy('name')->get();

        return view('operational.job-schedules.edit', compact('jobSchedule', 'job_advices', 'buildings', 'rooms', 'technicians'));
    }

    private function buildFallbackRentalTeamRows(JobSchedule $jobSchedule)
    {
        $jobSchedule->loadMissing([
            'jobScheduleRooms.jobSchedule.jobAssignSchedules.team',
            'jobScheduleRooms.jobAdviceRoom.rentalProduct',
            'jobScheduleRooms.rentals.jobAdviceRoom.rentalProduct',
            'jobScheduleRooms.roomAssignment.team',
            'jobScheduleRooms.roomAssignment.jobAssignSchedule.team',
            'jobScheduleRooms.materialReturn',
            'jobScheduleRooms.room',
            'jobAssignSchedules.team',
            'jobAdvice.customer',
            'room',
        ]);

        if ($jobSchedule->jobScheduleRooms->isNotEmpty()) {
            return $jobSchedule->jobScheduleRooms;
        }

        if (!in_array(strtolower((string) $jobSchedule->type), ['remove', 'rv', 'remove_free', 'remove free', 'rf'], true)) {
            return collect();
        }

        $jobScheduleRoomName = $jobSchedule->getRawOriginal('room_name') ?: $jobSchedule->room?->room_name;

        if (!$jobSchedule->room_id && !$jobScheduleRoomName) {
            return collect();
        }

        $unitQuery = UnitOnWall::with(['rental', 'room'])
            ->where('building_id', $jobSchedule->building_id);

        if ($jobSchedule->jobAdvice?->customer_id) {
            $unitQuery->where('customer_id', $jobSchedule->jobAdvice->customer_id);
        }

        if ($jobSchedule->room_id) {
            $unitQuery->where('room_id', $jobSchedule->room_id);
        } elseif ($jobScheduleRoomName) {
            $unitQuery->where('room_name', $jobScheduleRoomName);
        }

        $unitOnWall = $unitQuery
            ->whereIn('status', array_merge($this->activeUnitOnWallStatusesForScheduling(), ['removed']))
            ->latest('id')
            ->first();

        $fallbackRoom = new \App\Models\JobScheduleRoom([
            'job_schedule_id' => $jobSchedule->id,
            'room_id' => $jobSchedule->room_id ?: $unitOnWall?->room_id,
            'room_name' => $jobScheduleRoomName ?: $unitOnWall?->room_name ?: $jobSchedule->room?->room_name,
            'status' => \App\Models\JobScheduleRoom::STATUS_PENDING,
            'notes' => 'Fallback display row for remove job without room linkage.',
        ]);

        $fallbackRoom->exists = false;
        $fallbackRoom->setAttribute('fallback_rental_name', $unitOnWall?->rental?->rental_name ?? $unitOnWall?->rental_name ?? '-');
        $fallbackRoom->setRelation('jobSchedule', $jobSchedule);
        $fallbackRoom->setRelation('jobAdviceRoom', null);
        $fallbackRoom->setRelation('rentals', collect());
        $fallbackRoom->setRelation('roomAssignment', null);
        $fallbackRoom->setRelation('materialReturn', null);
        $fallbackRoom->setRelation('room', $unitOnWall?->room ?? $jobSchedule->room);

        return collect([$fallbackRoom]);
    }

    public function update(Request $request, JobSchedule $jobSchedule)
    {
        // Check if job is terminated - cannot be edited or assigned
        if ($jobSchedule->status === 'terminated') {
            \Log::warning("Attempt to update terminated job: {$jobSchedule->id}");
            return response()->json([
                'status' => 'error',
                'message' => 'Job ini sudah di-terminate karena Contract Termination dan tidak dapat diubah.'
            ], 403);
        }

        // Check if this is a partial update (only schedule_date, internal_notes, or status change)
        // Partial update: only has schedule_date, internal_notes, or status, but NOT job_advice_id, type, building_id, etc.
        $hasPartialFields = $request->has('schedule_date') || $request->has('internal_notes') || $request->has('status') || $request->has('assigned_technician_id') || $request->has('team_id');
        $hasFullFields = $request->has('job_advice_id') || $request->has('type') || $request->has('building_id');
        
        // Partial update: has partial fields but NOT full fields (for form submission like "Done Job" button or AJAX)
        $isPartialUpdate = $hasPartialFields && !$hasFullFields;

        if ($isPartialUpdate) {
            // Partial update validation (only for schedule_date, internal_notes, and status)
            $validator = Validator::make($request->all(), [
                'schedule_date' => 'nullable|date',
                'internal_notes' => 'nullable|string',
                'status' => 'nullable|in:scheduled,in_progress,completed,cancelled,pending,new_job,assign_team,assign_material,barang_dipersiapkan,barang_siap_diambil,barang_diambil,teknisi_tiba_dilokasi,meninggalkan_lokasi,teknisi_sedang_pengerjaan,teknisi_selesai_pengerjaan,done_job,suspend,dpf,undone',
                'assigned_technician_id' => 'nullable|exists:users,id',
                'team_id' => 'nullable|exists:teams,id'
            ]);

            if ($validator->fails()) {
                \Log::error("Validation failed for JobSchedule {$jobSchedule->id}", $validator->errors()->toArray());
                return response()->json([
                    'status' => 'error',
                    'errors' => $validator->errors()
                ], 422);
            }

            // MOM15: Allow schedule_date change as long as status is not done_job or completed
            if ($request->has('schedule_date') && $request->schedule_date != $jobSchedule->schedule_date) {
                $finalStatuses = ['done_job', 'completed', 'suspend', 'dpf', 'cancelled'];
                if (in_array($jobSchedule->status, $finalStatuses)) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Maaf sudah tidak dapat merubah schedule date karena pekerjaan sudah selesai atau dibatalkan'
                    ], 422);
                }
            }

            // Tanggal Job tidak boleh mundur dari tanggal kontrak.
            if ($request->has('schedule_date')) {
                $dateMessage = $this->jobScheduleDateBeforeContractMessage($jobSchedule->jobAdvice, $request->schedule_date);
                if ($dateMessage) {
                    return response()->json([
                        'status' => 'error',
                        'message' => $dateMessage,
                        'errors' => ['schedule_date' => [$dateMessage]],
                    ], 422);
                }
            }

            // Perform partial update
            $updateData = [];
            if ($request->has('schedule_date')) {
                $updateData['schedule_date'] = $request->schedule_date;
            }
            if ($request->has('internal_notes')) {
                $updateData['internal_notes'] = $request->internal_notes;
            }
            if ($request->has('assigned_technician_id')) {
                $updateData['assigned_technician_id'] = $request->assigned_technician_id;
            }

            // MOM: Handle Team Assignment (Create JobAssignSchedule)
            if ($request->has('team_id') && $request->team_id) {
                // NEW VALIDATION: Check if we can assign team
                $validation = $this->validateMakeAssignTeam($jobSchedule, $updateData['schedule_date'] ?? null);
                if ($validation !== true) {
                    return response()->json($validation, 422);
                }

                // Determine siblings for propagation
                // Priority 1: Use target_job_ids from frontend confirmation dialog
                // Priority 2: Auto-discover siblings based on job_advice_id
                $siblingJobSchedules = collect([$jobSchedule]);
                
                if ($request->has('target_job_ids') && is_array($request->target_job_ids) && count($request->target_job_ids) > 0) {
                    // Use explicit target IDs (excluding self)
                    $siblingIds = array_filter($request->target_job_ids, fn($id) => $id != $jobSchedule->id);
                    if (!empty($siblingIds)) {
                        $siblings = \App\Models\JobSchedule::whereIn('id', $siblingIds)->get();
                        $siblingJobSchedules = $siblingJobSchedules->merge($siblings);
                    }
                } elseif ($jobSchedule->job_advice_id) {
                    // Fallback: Auto-discover siblings (same JA + Building + Type + Period)
                    // Remove the whereNull('job_number') condition to allow re-assignment
                    $siblingsQuery = \App\Models\JobSchedule::where('job_advice_id', $jobSchedule->job_advice_id)
                        ->where('building_id', $jobSchedule->building_id)
                        ->where('type', $jobSchedule->type)
                        ->where('id', '!=', $jobSchedule->id);
                        
                    // QA batch 4: saudara = kunjungan yang sama (JobSchedule::serviceVisitKey()) —
                    // seri rental lain di bulan yang sama ikut, bulan lain tidak.
                    $jobSchedule->constrainToSameServiceVisit($siblingsQuery);

                    $siblings = $siblingsQuery->get()
                        ->filter(fn ($sibling) => $sibling->isSameServiceVisitAs($jobSchedule))
                        ->values();
                    // QA 26 Nov 2026: Job Check Unit Only dan CSR yang belum bernomor jangan
                    // saling ikut sebagai saudara (lihat unassignedServiceFlowMarker()).
                    if (blank($jobSchedule->job_number)) {
                        $ownFlowMarker = $this->unassignedServiceFlowMarker($jobSchedule);
                        $siblings = $siblings
                            ->filter(fn ($sibling) => $this->unassignedServiceFlowMarker($sibling) === $ownFlowMarker)
                            ->values();
                    }
                    $siblingJobSchedules = $siblingJobSchedules->merge($siblings);
                }

                $documentNumberService = new DocumentNumberService();

                // MOM: Shared Job Number Logic
                // Group jobs by date. Jobs on the same date should share the same Job Number.
                // 1. Prepare list of jobs with their effective dates
                $jobsByDate = [];
                
                foreach ($siblingJobSchedules as $job) {
                    // Determine effective date: if it's the primary job being updated, use request date, else use existing date
                    $isPrimary = ($job->id == $jobSchedule->id);
                    $effectiveDate = $isPrimary && $request->has('schedule_date') 
                        ? $request->schedule_date 
                        : ($job->schedule_date instanceof \DateTime ? $job->schedule_date->format('Y-m-d') : $job->schedule_date);
                    
                    // Normalize date format
                    if ($effectiveDate) {
                        $effectiveDate = substr($effectiveDate, 0, 10);
                        if (!isset($jobsByDate[$effectiveDate])) {
                            $jobsByDate[$effectiveDate] = collect();
                        }
                        $jobsByDate[$effectiveDate]->push($job);
                    }
                }
                
                ksort($jobsByDate); // Process in date order
                
                // 2. Process each date group
                foreach ($jobsByDate as $date => $groupJobs) {
                    // A. Check External DB for existing Job Number (Same Context + Same Team + Same Date)
                    $refJob = $groupJobs->first();
                    $targetTeamId = $request->team_id;

                    // NEW VALIDATION: Check if we can assign team
                    $validation = $this->validateMakeAssignTeam($refJob);
                    if ($validation !== true) {
                        return response()->json($validation, 422);
                    }

                    $excludeIds = $siblingJobSchedules->pluck('id')->toArray();
                    
                    $existingExternalJob = \App\Models\JobSchedule::where('job_advice_id', $refJob->job_advice_id)
                        ->where('building_id', $refJob->building_id)
                        ->where('type', $refJob->type)
                        ->whereDate('schedule_date', $date)
                        ->whereNotIn('id', $excludeIds)
                        ->whereHas('jobAssignSchedules', function($q) use ($targetTeamId) {
                            $q->where('team_id', $targetTeamId)
                              ->where('status', '!=', 'cancelled');
                        })
                        ->whereNotNull('job_number')
                        ->first();
                        
                    $sharedJobNumber = $existingExternalJob ? $existingExternalJob->job_number : null;
                    
                    // B. If not found externally, check internal batch for valid existing number (Reuse case)
                    if (!$sharedJobNumber) {
                        foreach ($groupJobs as $job) {
                            // Check if this job ALREADY fits the criteria (Same Team + Same Date)
                            // We check the DB state of this job before we modify it
                            $hasSameTeam = $job->jobAssignSchedules()
                                ->where('team_id', $targetTeamId)
                                ->where('status', '!=', 'cancelled')
                                ->exists();

                            // Use loose comparison for date string vs object
                            $jobDate = $job->schedule_date instanceof \DateTime ? $job->schedule_date->format('Y-m-d') : $job->schedule_date;
                            $isSameDate = substr($jobDate, 0, 10) === $date;
                            
                            if ($job->job_number && $hasSameTeam && $isSameDate) {
                                $sharedJobNumber = $job->job_number;
                                break;
                            }
                        }
                    }

                    // C. If still not found, generate NEW
                    if (!$sharedJobNumber) {
                        $refJob->loadMissing('jobAdvice', 'jobScheduleRooms.rentals.jobAdviceRoom.rentalProduct');
                        $documentType = $this->documentTypeForJobSchedule($refJob);
                        $sharedJobNumber = $documentNumberService->generate(
                            $documentType,
                            null,
                            $refJob->building_id,
                            $refJob->jobAdvice?->contract_id ?? null,
                            $refJob->jobAdvice?->quotation_id ?? null,
                            null,
                            null,
                            null,
                            $date
                        );
                    }
                    
                    // 3. Apply updates to all jobs in this date group
                    foreach ($groupJobs as $sibling) {
                        // Protect custom assignments
                        $hasCustom = $sibling->jobScheduleRooms()->whereHas('roomAssignment', function($q) {
                             $q->where('is_custom', true)->where('status', '!=', 'cancelled');
                        })->exists();

                        if ($hasCustom) {
                             continue;
                        }

                        // Cancel existing assignments
                        \App\Models\JobAssignSchedule::where('job_schedule_id', $sibling->id)
                             ->where('status', '!=', 'cancelled')
                             ->where('team_id', '!=', $request->team_id)
                             ->update(['status' => 'cancelled']);
                        
                        // Create Assignment
                        $jobAssignSchedule = \App\Models\JobAssignSchedule::firstOrCreate(
                            [
                                'job_schedule_id' => $sibling->id,
                                'team_id' => $request->team_id,
                            ],
                            [
                                'assigned_by' => auth()->id(),
                                'assigned_date' => now()->toDateString(),
                                'status' => 'assigned',
                                'created_by' => auth()->id()
                            ]
                        );

                        if ($jobAssignSchedule->status === 'cancelled') {
                            $jobAssignSchedule->update(['status' => 'assigned']);
                        }

                        app(\App\Services\Warehouse\InventoryIssuingService::class)
                            ->syncRoomAssignmentsForJobSchedule(
                                $sibling,
                                (int) $request->team_id,
                                (int) $jobAssignSchedule->id,
                                $jobAssignSchedule->assigned_date?->toDateString()
                            );

                        // Update Job Attributes. Do not overwrite an existing job number:
                        // re-assigning a team must not mutate historical IF/RF/IR numbers.
                        $siblingUpdates = [
                            'status' => 'assign_team',
                            'assign_date' => now()->toDateString(),
                            'job_number' => $sibling->job_number ?: $sharedJobNumber
                        ];
                        
                        $sibling->update($siblingUpdates);

                        // Auto-create Material Issue items
                        $jobType = strtolower($sibling->type ?? '');
                        if (!in_array($jobType, ['remove', 'remove_free', 'remove free', 'check'])) {
                            $this->autoCreateMaterialIssue($jobAssignSchedule);
                        }
                    }
                }
                
                // Update primary job status
                $updateData['status'] = 'assign_team';
            }
            
            // Handle status change with auto-creation logic
            $oldStatus = $jobSchedule->status;
            if ($request->has('status')) {
                $transitionValidation = $this->validateWebCompletionTransition($jobSchedule, $request->status);
                if ($transitionValidation !== true) {
                    return response()->json($transitionValidation, 422);
                }

                if (in_array($request->status, ['suspend', 'dpf'], true)) {
                    $jobSchedule = $this->jobForSelectedRooms($jobSchedule, (array) $request->input('room_ids', []));
                }

                $updateData['status'] = $request->status;
                
                // MOM13: Auto-fill dates based on status changes
                $newStatus = $request->status;
                
                // 1. Assign Date: ketika status berubah ke assign_team
                // This is now handled in the propagation loop above for team assignments.
                // Keep this check for cases where status is set to assign_team without team_id being present in request.
                if ($newStatus === 'assign_team' && !$jobSchedule->assign_date) {
                    $updateData['assign_date'] = now()->toDateString();
                }
                
                // 2. Issue Date: ketika status berubah ke barang_diambil
                if ($newStatus === 'barang_diambil' && !$jobSchedule->issue_date) {
                    $updateData['issue_date'] = now()->toDateString();
                }
                
                // 3. BA Date & BA Number: ketika status berubah ke completion statuses
                $completionStatuses = ['completed', 'done_job', 'suspend', 'dpf'];
                if (in_array($newStatus, $completionStatuses)) {
                    // Set BA Date jika belum ada
                    if (!$jobSchedule->ba_date) {
                        $updateData['ba_date'] = now()->toDateString();
                    }
                    
                    // Generate BA Number jika belum ada
                    if (!$jobSchedule->ba_number) {
                        $updateData['ba_number'] = $this->generateBANumber($jobSchedule);
                    }
                }

                // 4. Transaction Code for Suspend/DPF
                if (in_array($newStatus, ['suspend', 'dpf'])) {
                     if (!$jobSchedule->job_reference_number) {
                         $codeType = $newStatus === 'suspend' ? 'SUS' : 'DPF';
                         $updateData['job_reference_number'] = $this->generateTransactionCode($jobSchedule, $codeType);
                     }
                }
                
                // 5. Auto-fill postal_code, district, sub_district from building if empty
                if ($jobSchedule->building_id && $jobSchedule->building) {
                    $building = $jobSchedule->building;
                    if (!$jobSchedule->postal_code && ($building->kode_pos || $building->postal_code)) {
                        $updateData['postal_code'] = $building->kode_pos ?? $building->postal_code;
                    }
                    if (!$jobSchedule->district && $building->district) {
                        $updateData['district'] = $building->district->name;
                    }
                    if (!$jobSchedule->sub_district && $building->subdistrict) {
                        $updateData['sub_district'] = $building->subdistrict->name;
                    }
                }
            }
            $updateData['updated_by'] = Auth::id();

            if (isset($updateData['status']) && in_array($updateData['status'], ['completed', 'done_job'], true)) {
                $this->completeScheduleRoomsFromWeb($jobSchedule);
            }

            $jobSchedule->update($updateData);

            if (
                isset($updateData['status'])
                && $oldStatus !== 'cancelled'
                && $updateData['status'] === 'cancelled'
                && in_array(strtolower((string) $jobSchedule->type), ['remove_free', 'remove free'], true)
            ) {
                $cancelledRemoveJob = $jobSchedule->fresh();
                $restoredSerials = app(\App\Services\Operational\CancelledRemoveFreeSerialRestoreService::class)
                    ->restore($cancelledRemoveJob, true);
                if ($restoredSerials->isNotEmpty()) {
                    \Log::info("Restored {$restoredSerials->count()} SN(s) to In Use after cancelling Remove Free {$jobSchedule->job_number}.");
                }

                $createdCsrCount = $this->ensureFirstServiceAfterCancelledRemoveFree($cancelledRemoveJob);
                if ($createdCsrCount > 0) {
                    \Log::info("Auto-created {$createdCsrCount} CSR schedule(s) after cancelling Remove Free {$jobSchedule->job_number}.");
                }
            }
            
            // AUTO-EXECUTE LOGIC when status changes to completion statuses
            // MOM13: completed, done_job, suspend (selesai tanpa tagih), dpf (selesai tetap tagih)
            // Extracted to runCompletionAutomation() so the web "Done Job with BA" path
            // (completeWithBa) reuses the EXACT same downstream automation instead of duplicating it.
            if (isset($updateData['status'])) {
                $this->runCompletionAutomation($jobSchedule, $updateData['status'], $updateData);
            }

            // If request expects JSON, return JSON response
            if ($request->expectsJson() || $request->header('Accept') === 'application/json') {
                return response()->json([
                    'status' => 'success',
                    'message' => 'Job schedule updated successfully',
                    'data' => $jobSchedule->fresh()
                ]);
            }

            // Otherwise redirect back (for form submission like "Done Job" button)
            return redirect()->route('operational.job-schedules.show', $jobSchedule->id)
                ->with('success', 'Job schedule updated successfully');
        }

        // Full update validation
        $validator = Validator::make($request->all(), [
            'job_advice_id' => 'sometimes|required|exists:job_advices,id',
            'type' => 'sometimes|required|in:install,service,maintenance,removal,trial',
            'building_id' => 'sometimes|required|exists:buildings,id',
            'room_id' => 'nullable|exists:master_rooms,id',
            'schedule_date' => 'sometimes|required|date',
            'expected_date' => 'nullable|date',
            'assigned_technician_id' => 'nullable|exists:users,id',
            'internal_notes' => 'nullable|string',
            'status' => 'sometimes|required|in:scheduled,in_progress,completed,cancelled,pending,new_job,assign_team,assign_material,barang_dipersiapkan,barang_siap_diambil,barang_diambil,teknisi_tiba_dilokasi,meninggalkan_lokasi,teknisi_sedang_pengerjaan,teknisi_selesai_pengerjaan,done_job,suspend,dpf',
            'period' => 'nullable|string|max:50',
            'reference_number' => 'nullable|string|max:50',
            'day' => 'nullable|string|max:50',
            'postal_code' => 'nullable|string|max:10',
            'district' => 'nullable|string|max:100',
            'sub_district' => 'nullable|string|max:100'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            // Get job advice details (Use existing ID if not in request)
            $jobAdviceId = $request->input('job_advice_id', $jobSchedule->job_advice_id);
            $jobAdvice = \App\Models\JobAdvice::with(['customer', 'contract'])->find($jobAdviceId);

            // Tanggal Job tidak boleh mundur dari tanggal kontrak.
            if ($request->has('schedule_date')) {
                $dateMessage = $this->jobScheduleDateBeforeContractMessage($jobAdvice, $request->input('schedule_date'));
                if ($dateMessage) {
                    return response()->json([
                        'status' => 'error',
                        'message' => $dateMessage,
                        'errors' => ['schedule_date' => [$dateMessage]],
                    ], 422);
                }
            }
            
            $oldStatus = $jobSchedule->status;
            $newStatus = $request->input('status', $jobSchedule->status);
            $transitionValidation = $this->validateWebCompletionTransition($jobSchedule, $newStatus);
            if ($transitionValidation !== true) {
                return response()->json($transitionValidation, 422);
            }
            
            // MOM13: Prepare auto-fill data based on status changes
            $autoFillData = [];
            
            // 1. Assign Date
            if ($newStatus === 'assign_team' && !$jobSchedule->assign_date) {
                $autoFillData['assign_date'] = now()->toDateString();
            }
            
            // 2. Issue Date  
            if ($newStatus === 'barang_diambil' && !$jobSchedule->issue_date) {
                $autoFillData['issue_date'] = now()->toDateString();
            }
            
            // 3. BA Date & BA Number
            $completionStatuses = ['completed', 'done_job', 'suspend', 'dpf'];
            if (in_array($newStatus, $completionStatuses)) {
                if (!$jobSchedule->ba_date) {
                    $autoFillData['ba_date'] = now()->toDateString();
                }
                if (!$jobSchedule->ba_number) {
                    $autoFillData['ba_number'] = $this->generateBANumber($jobSchedule);
                }
            }
            
            // 4. Auto-fill location data from building if empty
            // Only if building_id is provided or exists
            $buildingId = $request->input('building_id', $jobSchedule->building_id);
            if ($buildingId) {
                $building = \App\Models\Building::with(['district', 'subdistrict'])->find($buildingId);
                if ($building) {
                    if (!$request->postal_code && !$jobSchedule->postal_code && ($building->kode_pos || $building->postal_code)) {
                        $autoFillData['postal_code'] = $building->kode_pos ?? $building->postal_code;
                    }
                    if (!$request->district && !$jobSchedule->district && $building->district) {
                        $autoFillData['district'] = $building->district->name;
                    }
                    if (!$request->sub_district && !$jobSchedule->sub_district && $building->subdistrict) {
                        $autoFillData['sub_district'] = $building->subdistrict->name;
                    }
                }
            }
            
            // Update with fallbacks to existing values
            if (in_array($newStatus, ['completed', 'done_job'], true)) {
                $this->completeScheduleRoomsFromWeb($jobSchedule);
            }

            $jobSchedule->update(array_merge([
                'type' => $request->input('type', $jobSchedule->type),
                'job_advice_id' => $jobAdviceId,
                'building_id' => $buildingId,
                'room_id' => $request->input('room_id', $jobSchedule->room_id),
                'schedule_date' => $request->input('schedule_date', $jobSchedule->schedule_date),
                'expected_date' => $request->input('expected_date', $jobSchedule->expected_date),
                'assigned_technician_id' => $request->input('assigned_technician_id', $jobSchedule->assigned_technician_id),
                'internal_notes' => $request->input('internal_notes', $jobSchedule->internal_notes),
                'status' => $newStatus,
                'company_name' => $jobAdvice->customer->name ?? $jobSchedule->company_name,
                'contract_number' => $jobAdvice->contract->contract_number ?? $jobSchedule->contract_number,
                'period' => $request->input('period', $jobSchedule->period),
                'reference_number' => $request->input('reference_number', $jobSchedule->reference_number),
                'day' => $request->input('day', $jobSchedule->day),
                'postal_code' => $request->input('postal_code', $jobSchedule->postal_code),
                'district' => $request->input('district', $jobSchedule->district),
                'sub_district' => $request->input('sub_district', $jobSchedule->sub_district),
                'updated_by' => Auth::id()
            ], $autoFillData));

            if (
                $oldStatus !== 'cancelled'
                && $newStatus === 'cancelled'
                && in_array(strtolower((string) $jobSchedule->type), ['remove_free', 'remove free'], true)
            ) {
                $cancelledRemoveJob = $jobSchedule->fresh();
                $restoredSerials = app(\App\Services\Operational\CancelledRemoveFreeSerialRestoreService::class)
                    ->restore($cancelledRemoveJob, true);
                if ($restoredSerials->isNotEmpty()) {
                    \Log::info("Restored {$restoredSerials->count()} SN(s) to In Use after cancelling Remove Free {$jobSchedule->job_number}.");
                }

                $createdCsrCount = $this->ensureFirstServiceAfterCancelledRemoveFree($cancelledRemoveJob);
                if ($createdCsrCount > 0) {
                    \Log::info("Auto-created {$createdCsrCount} CSR schedule(s) after cancelling Remove Free {$jobSchedule->job_number}.");
                }
            }


            // MOM: Handle Team Assignment (Linked to JobAssignSchedule)
            // Fix: Explicitly handle team_id from request which is sent by frontend but ignored by JobSchedule update
            if ($request->has('team_id') && $request->team_id) {
                $jobAssignSchedule = \App\Models\JobAssignSchedule::updateOrCreate(
                    ['job_schedule_id' => $jobSchedule->id],
                    [
                        'team_id' => $request->team_id,
                        'assigned_by' => Auth::id(),
                        'assigned_date' => now(), // Default to today
                        'status' => 'assigned',
                        'notes' => $request->internal_notes,
                        'created_by' => Auth::id(), // ignored on update
                        'updated_by' => Auth::id()
                    ]
                );

                app(\App\Services\Warehouse\InventoryIssuingService::class)
                    ->syncRoomAssignmentsForJobSchedule(
                        $jobSchedule,
                        (int) $request->team_id,
                        (int) $jobAssignSchedule->id,
                        $jobAssignSchedule->assigned_date?->toDateString()
                    );
                
                // Also update job schedule assign_date if needed
                if (!$jobSchedule->assign_date) {
                    $jobSchedule->update(['assign_date' => now()]);
                }

                $this->ensureAssignedJobNumber($jobSchedule, (int) $request->team_id);
            }

            // STUDY CASE: Propagate Team Assignment and Status to Sibling Jobs (Same JA + Building + Type)
            // "When assigned in Job View, it should propagate to all rooms/siblings"
            if ($request->has('assigned_technician_id') || $request->has('status') || $request->has('team_id')) {
                // Determine target siblings:
                // Option A: If 'target_job_ids' is provided (from confirmation dialog), strict propagation to those IDs only.
                // Option B: If NOT provided, use auto-discovery logic (default behavior).
                
                $siblings = collect();
                
                if ($request->has('target_job_ids') && is_array($request->target_job_ids) && count($request->target_job_ids) > 0) {
                     // Exclude the current job from target_job_ids (it's already updated above)
                     $siblingIds = array_filter($request->target_job_ids, fn($id) => $id != $jobSchedule->id);
                     $siblings = JobSchedule::whereIn('id', $siblingIds)->get();
                } else {
                     // Find siblings: Same Job Advice, Same Building, Same Type, Same Schedule Date
                     $siblings = JobSchedule::where('job_advice_id', $jobSchedule->job_advice_id)
                        ->where('building_id', $jobSchedule->building_id)
                        ->where('type', $jobSchedule->type) 
                        ->where('id', '!=', $jobSchedule->id) // Exclude self
                        ->whereDate('schedule_date', $jobSchedule->schedule_date) // Ensure same day
                        ->get();
                }

                $propagationData = [];
                if ($request->has('assigned_technician_id')) {
                    $propagationData['assigned_technician_id'] = $request->assigned_technician_id;
                }
                
                // Always propagate status when team is being assigned
                if ($request->has('status')) {
                    $propagationData['status'] = $request->status;
                } elseif ($request->has('team_id')) {
                    // If team is being assigned but no explicit status, set to assign_team
                    $propagationData['status'] = 'assign_team';
                }

                if (!empty($propagationData) || $request->has('team_id')) {
                    foreach ($siblings as $sibling) {
                        if (!empty($propagationData)) {
                            if (isset($propagationData['status'])) {
                                $siblingValidation = $this->validateWebCompletionTransition($sibling, $propagationData['status']);
                                if ($siblingValidation !== true) {
                                    \Log::warning('Skipping sibling status propagation because status flow is not ready', [
                                        'job_schedule_id' => $sibling->id,
                                        'job_number' => $sibling->job_number,
                                        'current_status' => $sibling->status,
                                        'target_status' => $propagationData['status'],
                                        'reason' => $siblingValidation['message'] ?? null,
                                    ]);
                                    continue;
                                }

                                if (in_array($propagationData['status'], ['completed', 'done_job'], true)) {
                                    $this->completeScheduleRoomsFromWeb($sibling);
                                }
                            }

                            $sibling->update($propagationData);
                        }
                        
                        // Propagate Team Assignment (JobAssignSchedule)
                        if ($request->has('team_id') && $request->team_id) {
                             $siblingJobAssignSchedule = \App\Models\JobAssignSchedule::updateOrCreate(
                                ['job_schedule_id' => $sibling->id],
                                [
                                    'team_id' => $request->team_id,
                                    'assigned_by' => Auth::id(),
                                    'assigned_date' => now(),
                                    'status' => 'assigned',
                                    'notes' => $request->internal_notes,
                                    'created_by' => Auth::id(),
                                    'updated_by' => Auth::id()
                                ]
                            );

                            app(\App\Services\Warehouse\InventoryIssuingService::class)
                                ->syncRoomAssignmentsForJobSchedule(
                                    $sibling,
                                    (int) $request->team_id,
                                    (int) $siblingJobAssignSchedule->id,
                                    $siblingJobAssignSchedule->assigned_date?->toDateString()
                                );
                            
                            // Also update sibling assign_date
                            if (!$sibling->assign_date) {
                                $sibling->update(['assign_date' => now()]);
                            }

                            $this->ensureAssignedJobNumber($sibling, (int) $request->team_id);
                        }
                        
                    }
                }
            }

            // AUTO-GENERATE INVOICE when job status changes to completion statuses (Berdasarkan BRD)
            // MOM8: Skip invoice untuk install free/trial job
            // MOM13: completed, done_job, dpf trigger invoice. suspend = no invoice
            $completionStatuses = ['completed', 'done_job', 'suspend', 'dpf'];
            $invoiceTriggerStatuses = ['completed', 'done_job', 'dpf']; // Suspend TIDAK trigger invoice
            if (!in_array($oldStatus, $completionStatuses) && in_array($request->status, $completionStatuses)) {
                // Only trigger invoice for completed, done_job, and dpf (NOT for suspend)
                if (in_array($request->status, $invoiceTriggerStatuses)) {
                    // Check if this is install free/trial job
                    $isInstallFreeOrTrial = $this->isInstallFreeOrTrial($jobSchedule, $jobAdvice);
                    
                    if ($jobAdvice->contract_id && !$isInstallFreeOrTrial) {
                        $this->triggerAutoInvoiceGeneration($jobAdvice->contract_id);
                    }
                } else {
                }
            }

                // AUTO-CREATE UNIT ON WALL when install job is completed
                // "untuk unit yang sudah terpasang akan otomatis terdata di unit-on-walls"
                // MOM8: Remove job hanya dibuat SETELAH Unit On Wall berhasil dibuat
                $unitOnWallCreated = false;
                // 'change' is the schedule type a Change Rental / Change Unit JA produces: it
                // physically installs a unit too, so its unit must land on the wall as well.
                $installTypes = ['install', 'Install', 'Install Free', 'install_free', 'change', 'change_rental', 'change rental'];
                if (in_array($jobSchedule->type, $installTypes) && $jobSchedule->areAllRoomsCompleted()) {
                    $unitOnWallCreated = $this->autoCreateUnitOnWall($jobSchedule, $jobAdvice);
                }

                if ($jobAdvice && in_array(strtolower((string) $jobSchedule->type), ['install'], true)) {
                    $this->generateUnitOnlyCheckSchedulesAfterInstall($jobSchedule, $jobAdvice);
                }
                
                // MOM8: AUTO-CREATE REMOVE JOB only if Unit On Wall was successfully created
                // "remove job ada ketika memang terpasang. karena banyak kejadian trial tapi unit ga kepasang"
                // "harus setelah unit on wall terpasang baru generate remove job, jika unit on wall tidak ada maka jangan auto generate remove job"
                // UPDATE: Untuk Install Free → langsung create remove job setelah install selesai
                // Untuk Install biasa → remove job baru dibuat setelah semua service period selesai (di cek di service job completion)
                if (in_array($jobSchedule->type, $installTypes) && $jobAdvice && $jobAdvice->remove_date && $this->installFreeNeedsRemoveFree($jobSchedule, $jobAdvice, (bool) $unitOnWallCreated)) {
                    // Cek apakah ini Install Free atau Install biasa
                    // IMPORTANT: Check from jobAdvice->type, not jobSchedule->type
                    // Because jobSchedule->type is normalized to "install" for enum consistency
                    $isInstallFree = false;
                    if ($jobAdvice && $jobAdvice->type) {
                        $jaTypeLower = strtolower(trim($jobAdvice->type));
                        $isInstallFree = ($jaTypeLower === 'install_free' || $jaTypeLower === 'install free');
                    }
                    
                    if ($isInstallFree) {
                        // Install Free: Langsung create remove_free job using the correct method
                        $jobAdviceController = new \App\Http\Controllers\Marketing\JobAdviceController();
                        $jobAdviceController->generateRemoveFreeSchedule($jobAdvice, $jobSchedule);
                    } else {
                        // Install biasa: Remove job akan dibuat setelah semua service period selesai
                        // MOM13: First service sudah dibuat bersamaan dengan install job
                    }
                } elseif (in_array($jobSchedule->type, $installTypes) && $jobAdvice && $jobAdvice->remove_date && !$unitOnWallCreated) {
                } elseif (in_array($jobSchedule->type, $installTypes) && $jobAdvice && !$jobAdvice->remove_date) {
                    \Log::warning("Skipping remove job creation for install job {$jobSchedule->job_number} (type: {$jobSchedule->type}) because remove_date is not set in Job Advice {$jobAdvice->job_advice_number}");
                }
                
                // AUTO-REMOVE/HIDE UNIT ON WALL when remove job is completed
                // "ketika remove job sudah selesai, unit on wall akan otomatis ter-hide/removed"
                if (
                    in_array($jobSchedule->type, ['remove', 'remove_free', 'remove free'], true)
                    && in_array($newStatus, ['completed', 'done_job'], true)
                ) {
                    $this->autoRemoveUnitOnWall($jobSchedule, $jobAdvice);
                    
                    // MOM8: Skip invoice untuk remove job dari install free/trial
                    // Check if the original install job was install free/trial
                    $isInstallFreeOrTrial = $this->isRemoveJobFromInstallFree($jobSchedule, $jobAdvice);
                    
                    if ($jobAdvice->contract_id && !$isInstallFreeOrTrial) {
                        $this->triggerAutoInvoiceGeneration($jobAdvice->contract_id);
                    }
                }
                
                // MOM13: When the FIRST service/check completes, generate ALL remaining periods
                // at once. Standalone Service JAs create their first job as service_routine, so
                // include it alongside service/service_first.
                if (in_array(strtolower((string) $jobSchedule->type), ['service', 'service_first', 'service_routine'], true)) {
                    // First service/check completed - fan out refill services or unit-only checks
                    $this->generateFollowUpServiceSchedules($jobSchedule, $jobAdvice);

                    // Check if this is the LAST service and create remove job
                    $this->checkAndCreateRemoveJobAfterAllServicesComplete($jobSchedule, $jobAdvice);

                    // Auto-update last_service_date in UnitOnWall when service job is completed
                    $this->autoUpdateUnitOnWallLastServiceDate($jobSchedule, $jobAdvice);
                }

                // Ganti Rental: move the contract + remaining service periods onto the new
                // rental and raise the RV job that returns the replaced unit. No-ops for
                // every other job type.
                app(\App\Services\Operational\ChangeRentalCompletionService::class)
                    ->handleCompletedJob($jobSchedule->fresh(), $jobAdvice);

                // Extra: raise the standalone invoice for a "With Invoicing: Yes" Extra job.
                // No-ops for every other job type.
                app(\App\Services\Operational\ExtraJobInvoiceService::class)
                    ->handleCompletedJob($jobSchedule->fresh(), $jobAdvice);

                // AUTO-REMOVE/HIDE UNIT ON WALL when remove job is completed
                // "ketika remove job sudah selesai, unit on wall akan otomatis ter-hide/removed"
                if (
                    in_array($jobSchedule->type, ['remove', 'remove_free', 'remove free'], true)
                    && in_array($newStatus, ['completed', 'done_job'], true)
                ) {
                    $this->autoRemoveUnitOnWall($jobSchedule, $jobAdvice);
                }

            return response()->json([
                'status' => 'success',
                'message' => 'Job schedule updated successfully',
                'data' => $jobSchedule->load(['jobAdvice.customer', 'building', 'room', 'assignedTechnician'])
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Error updating job schedule: ' . $e->getMessage()
            ], 500);
        }
    }

    public function destroy(JobSchedule $jobSchedule)
    {
        try {
            $jobSchedule->delete();
            return response()->json([
                'status' => 'success',
                'message' => 'Job schedule deleted successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Error deleting job schedule: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Check Assignments for Sibling Jobs
     * Used for Team Assignment Confirmation Dialog
     */
    public function checkAssignments($id)
    {
        try {
            $jobSchedule = JobSchedule::with(['jobAssignSchedules.team', 'room'])->find($id);
            if (!$jobSchedule) {
                return response()->json(['status' => 'error', 'message' => 'Job not found'], 404);
            }
            
            // Find siblings
            $siblings = JobSchedule::with(['jobAssignSchedules.team', 'room', 'jobScheduleRooms.roomAssignment.team'])
                ->where('job_advice_id', $jobSchedule->job_advice_id)
                ->where('building_id', $jobSchedule->building_id)
                ->where('type', $jobSchedule->type)
                ->whereDate('schedule_date', $jobSchedule->schedule_date)
                ->get();
                
            $willAssign = [];
            $alreadyAssigned = [];
            
            // The team we are intending to assign
            $targetTeamId = request()->query('team_id');
            
            foreach ($siblings as $sibling) {
                // Check for custom assignment first (STUDY CASE B2)
                $customAssignment = $sibling->jobScheduleRooms->first()?->roomAssignment;
                $isCustom = $customAssignment ? $customAssignment->is_custom : false;
                
                // Get current assigned team
                $currentAssignment = $sibling->jobAssignSchedules()->where('status', '!=', 'cancelled')->orderBy('id', 'desc')->first();
                $currentTeamId = $currentAssignment ? $currentAssignment->team_id : null;
                $currentTeamName = $currentAssignment && $currentAssignment->team ? $currentAssignment->team->team_name : null;
                
                // Override with custom team if exists
                if ($isCustom && $customAssignment->team) {
                    $currentTeamId = $customAssignment->team_id;
                    $currentTeamName = $customAssignment->team->team_name;
                }

                $roomName = $sibling->room ? $sibling->room->room_name : ($sibling->room_name ?? 'Unknown Room');
                
                $item = [
                    'id' => $sibling->id,
                    'job_number' => $sibling->job_number,
                    'room_name' => $roomName,
                    'current_team_name' => $currentTeamName ?? 'Unassigned',
                    'current_team_id' => $currentTeamId,
                    'is_custom' => $isCustom
                ];
                
                // Classification Logic
                if ($isCustom) {
                    // Custom assignments are ALWAYS protected from global overwrite
                    $alreadyAssigned[] = $item;
                } elseif (!$currentTeamId) {
                    $willAssign[] = $item;
                } elseif ($targetTeamId && $currentTeamId == $targetTeamId) {
                    $willAssign[] = $item;
                } else {
                    $alreadyAssigned[] = $item;
                }
            }
            
            return response()->json([
                'status' => 'success',
                'will_assign' => $willAssign,
                'already_assigned' => $alreadyAssigned
            ]);
            
        } catch (\Exception $e) {
             return response()->json(['status' => 'error', 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Check if job has an active invoice (based on Contract and Period)
     * This logic is used to block Unpost BA / Undone Job
     */
    private function hasActiveInvoice(JobSchedule $jobSchedule)
    {
        $contractNumber = $jobSchedule->contract_number;
        $scheduleDate = $jobSchedule->schedule_date
            ? \Carbon\Carbon::parse($jobSchedule->schedule_date)
            : null;
        
        // Fallback to get contract from relations if column is null
        if (!$contractNumber) {
            if ($jobSchedule->jobAdvice && $jobSchedule->jobAdvice->contract) {
                $contractNumber = $jobSchedule->jobAdvice->contract->contract_number;
            } elseif ($jobSchedule->periodicJob && $jobSchedule->periodicJob->contract) {
                $contractNumber = $jobSchedule->periodicJob->contract->contract_number;
            }
        }

        if ($contractNumber) {
            $contract = \App\Models\Contract::with('billingGroup')->where('contract_number', $contractNumber)->first();

            // 1. Rental period invoice (period_invoice based)
            if ($contract && $contract->start_date && $scheduleDate) {
                $startDate = \Carbon\Carbon::parse($contract->start_date);
                $diffInMonths = $startDate->diffInMonths($scheduleDate);
                $periodName = "Period " . ($diffInMonths + 1);
                
                $hasInvoiceForPeriod = \App\Models\Invoice::where('contract_number', $contractNumber)
                    ->where('period_invoice', $periodName)
                    ->where('invoice_status', '!=', 'cancelled')
                    ->exists();
                    
                if ($hasInvoiceForPeriod) {
                    return true;
                }
            }

            // 2. Billing-group / monthly invoice (month-year based, period_invoice can be null)
            if ($scheduleDate) {
                $billingGroupId = $contract?->billingGroup?->id;

                $hasMonthlyInvoice = \App\Models\Invoice::where('invoice_status', '!=', 'cancelled')
                    ->whereMonth('invoice_date', $scheduleDate->month)
                    ->whereYear('invoice_date', $scheduleDate->year)
                    ->where(function ($query) use ($contractNumber, $billingGroupId) {
                        $query->where('contract_number', $contractNumber);

                        if ($billingGroupId) {
                            $query->orWhere('billing_group_id', $billingGroupId);
                        }
                    })
                    ->exists();

                if ($hasMonthlyInvoice) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Undone job - rollback from done_job status to undone
     * This clears ba_date and allows BA Date to be re-filled
     */
    public function undoneJob(Request $request, JobSchedule $jobSchedule)
    {
        try {
            DB::beginTransaction();
            
            // Only allow undone from done_job or completed status
            if (!in_array($jobSchedule->status, ['done_job', 'completed'])) {
                $msg = 'Undone hanya bisa dilakukan dari status done_job atau completed';
                if ($request->wantsJson()) {
                    return response()->json(['status' => 'error', 'message' => $msg], 422);
                }
                return redirect()->back()->with('error', $msg);
            }

            // [VALIDASI INVOICE] Check if job has an active invoice (Contract & Period based)
            if ($this->hasActiveInvoice($jobSchedule)) {
                $msg = 'Maaf, Job ini sudah memiliki Invoice yang aktif untuk periode kontrak ini. Silakan hapus atau batalkan invoice tersebut terlebih dahulu di menu Finance.';
                if ($request->wantsJson()) {
                    return response()->json(['status' => 'error', 'message' => $msg], 422);
                }
                return redirect()->back()->with('error', $msg);
            }
            
            // Store old status for logging
            $oldStatus = $jobSchedule->status;
            $oldBaDate = $jobSchedule->ba_date;
            
            // Cancel BA must not touch verification evidence. Job photos, PIC photo,
            // signature, JobReport.completed_at, and JobSchedule.completed_at are
            // historical proof of work and must stay visible after BA date correction.
            // The workflow is reopened by status + ba_date only.
            $jobSchedule->update([
                'status' => 'undone',
                'ba_date' => null,
                'internal_notes' => ($jobSchedule->internal_notes ?? '') . "\n[UNDONE] Status changed from {$oldStatus} to undone. Previous BA Date: " . ($oldBaDate ? $oldBaDate->format('Y-m-d') : 'N/A') . ". User can now refill BA Date.",
                'updated_by' => Auth::id()
            ]);
            
            DB::commit();
            
            \Log::info("🔄 Job {$jobSchedule->job_number} status changed from {$oldStatus} to undone by user " . Auth::id());
            
            if ($request->wantsJson()) {
                return response()->json(['status' => 'success', 'message' => 'Status berhasil diubah menjadi Undone.']);
            }
            
            return redirect()->back()->with('success', 'Status berhasil diubah menjadi Undone. Anda sekarang dapat mengisi ulang BA Date.');
            
        } catch (\Exception $e) {
            DB::rollback();
            \Log::error("❌ Error undone job: " . $e->getMessage());
            if ($request->wantsJson()) {
                return response()->json(['status' => 'error', 'message' => $e->getMessage()], 500);
            }
            return redirect()->back()->with('error', 'Gagal mengubah status: ' . $e->getMessage());
        }
    }

    /**
     * MOM15: Update BA Date only (without changing status)
     * Requires permission: operational.job-schedules.ba-date
     * Cannot edit if invoice already exists for this job's contract period
     */
    public function updateBaDate(Request $request, JobSchedule $jobSchedule)
    {
        try {
            // Check permission
            $user = Auth::user();
            $hasBaDatePermission = $user && (
                $user->hasPermission('operational.job-schedules.ba-date.update') ||
                $user->hasPermission('operational.job-schedules.ba-date')
            );
            
            if (!$hasBaDatePermission) {
                $msg = 'Anda tidak memiliki permission untuk mengubah BA Date.';
                if ($request->wantsJson()) {
                    return response()->json(['status' => 'error', 'message' => $msg], 403);
                }
                return redirect()->back()->with('error', $msg);
            }
            
            // Only allow editing BA Date for done_job, completed, atau undone (setelah Unpost BA, user bisa isi ulang BA date)
            if (!in_array($jobSchedule->status, ['done_job', 'completed', 'undone'])) {
                $msg = 'BA Date hanya bisa diubah untuk job yang sudah berstatus Done Job atau Completed.';
                if ($request->wantsJson()) {
                    return response()->json(['status' => 'error', 'message' => $msg], 422);
                }
                return redirect()->back()->with('error', $msg);
            }
            
            // Check if invoice exists
            if ($this->hasActiveInvoice($jobSchedule)) {
                $msg = 'BA Date tidak bisa diubah karena sudah ada Invoice aktif untuk periode kontrak ini. Silakan batalkan invoice terlebih dahulu.';
                if ($request->wantsJson()) {
                    return response()->json(['status' => 'error', 'message' => $msg], 422);
                }
                return redirect()->back()->with('error', $msg);
            }
            
            // Validate request
            $request->validate([
                'ba_date' => 'required|date'
            ]);
            
            $oldBaDate = $jobSchedule->ba_date;
            $newBaDate = $request->ba_date;
            $baDate = \Carbon\Carbon::parse($newBaDate)->startOfDay();

            // BA adalah bukti pekerjaan yang sudah selesai, jadi tidak boleh bertanggal
            // di masa depan. Ini menutup typo maju (mis. salah tahun), yang dampaknya
            // sama besar dengan typo mundur: ba_date menentukan actual_start_date
            // kontrak, yang dipakai untuk menentukan periode invoice.
            if ($baDate->greaterThan(\Carbon\Carbon::today())) {
                $msg = sprintf(
                    'BA Date tidak boleh melebihi hari ini (%s).',
                    \Carbon\Carbon::today()->format('d/m/Y')
                );
                if ($request->wantsJson()) {
                    return response()->json(['status' => 'error', 'message' => $msg], 422);
                }
                return redirect()->back()->with('error', $msg);
            }

            // Tanggal BA tidak boleh mundur dari tanggal assign tim atau Schedule Date, mana yang
            // lebih awal. Sama hari tetap sah (assign pagi, BA sore hari yang sama).
            $earliestBaDate = $jobSchedule->earliestBaDate();
            if ($earliestBaDate && $baDate->lessThan($earliestBaDate)) {
                $msg = sprintf(
                    'BA Date tidak boleh lebih awal dari %s.',
                    $earliestBaDate->format('d/m/Y')
                );
                if ($request->wantsJson()) {
                    return response()->json(['status' => 'error', 'message' => $msg], 422);
                }
                return redirect()->back()->with('error', $msg);
            }
            
            DB::beginTransaction();
            
            $updatePayload = [
                'ba_date' => $newBaDate,
                'internal_notes' => ($jobSchedule->internal_notes ?? '') . "\n[BA_DATE_EDIT] BA Date changed from " . ($oldBaDate ? \Carbon\Carbon::parse($oldBaDate)->format('Y-m-d') : 'N/A') . " to " . \Carbon\Carbon::parse($newBaDate)->format('Y-m-d') . " by " . (Auth::user()?->name ?: 'User ID: ' . Auth::id()) . " at " . now()->format('Y-m-d H:i:s'),
                'updated_by' => Auth::id()
            ];

            if ($jobSchedule->status === 'undone') {
                $restoreStatus = 'done_job';
                if (preg_match_all('/\[UNDONE\] Status changed from ([a-zA-Z0-9_]+) to undone/', $jobSchedule->internal_notes ?? '', $matches) && !empty($matches[1])) {
                    $lastPreviousStatus = end($matches[1]);
                    if (in_array($lastPreviousStatus, ['done_job', 'completed'], true)) {
                        $restoreStatus = $lastPreviousStatus;
                    }
                }

                $updatePayload['status'] = $restoreStatus;
            }

            // Tim 30 Nov 2026 (jawaban 1 Des): job hasil import Catalyst dikecualikan dari penagihan
            // (catalyst_backfill_at) supaya tidak tertagih dobel. Bila BA date-nya diganti user, itu
            // tanda job memang mau ditagih ulang di KGI: lepaskan tandanya supaya invoice terbentuk
            // otomatis (atau lewat Regenerate).
            if (!empty($jobSchedule->catalyst_backfill_at)) {
                $updatePayload['catalyst_backfill_at'] = null;
                $updatePayload['internal_notes'] .= "
[CATALYST_REBILL] Job import Catalyst dibuka untuk ditagih di KGI (import " . \Carbon\Carbon::parse($jobSchedule->catalyst_backfill_at)->format('Y-m-d') . ") karena BA Date diganti.";
            }

            $jobSchedule->update($updatePayload);

            $jobSchedule->refresh();
            $shouldAttemptInvoiceGeneration = in_array($jobSchedule->status, ['done_job', 'completed', 'dpf'], true)
                && $jobSchedule->jobAdvice
                && $jobSchedule->jobAdvice->contract_id
                && !$this->hasActiveInvoice($jobSchedule);
            $invoiceContractId = $shouldAttemptInvoiceGeneration ? $jobSchedule->jobAdvice->contract_id : null;
            
            DB::commit();

            if ($invoiceContractId) {
                $this->triggerAutoInvoiceGeneration($invoiceContractId);
            }
            
            \Log::info("📅 Job {$jobSchedule->job_number} BA Date changed from " . ($oldBaDate ? \Carbon\Carbon::parse($oldBaDate)->format('Y-m-d') : 'N/A') . " to " . \Carbon\Carbon::parse($newBaDate)->format('Y-m-d') . " by user " . Auth::id());
            
            if ($request->wantsJson()) {
                return response()->json([
                    'status' => 'success', 
                    'message' => 'BA Date berhasil diubah.',
                    'ba_date' => \Carbon\Carbon::parse($newBaDate)->format('Y-m-d')
                ]);
            }
            
            return redirect()->back()->with('success', 'BA Date berhasil diubah.');
            
        } catch (\Exception $e) {
            DB::rollback();
            \Log::error("❌ Error updating BA Date: " . $e->getMessage());
            if ($request->wantsJson()) {
                return response()->json(['status' => 'error', 'message' => $e->getMessage()], 500);
            }
            return redirect()->back()->with('error', 'Gagal mengubah BA Date: ' . $e->getMessage());
        }
    }

    public function dashboard()
    {
        $total_jobs = JobSchedule::count();
        $scheduled_jobs = JobSchedule::where('status', 'scheduled')->count();
        $in_progress_jobs = JobSchedule::where('status', 'in_progress')->count();
        $completed_jobs = JobSchedule::where('status', 'completed')->count();
        $cancelled_jobs = JobSchedule::where('status', 'cancelled')->count();

        $today_jobs = JobSchedule::whereDate('schedule_date', today())->count();
        $this_week_jobs = JobSchedule::whereBetween('schedule_date', [now()->startOfWeek(), now()->endOfWeek()])->count();

        $recent_jobs = JobSchedule::with(['company', 'building'])
            ->orderBy('created_at', 'desc')
            ->limit(10)
            ->get();

        $jobs_by_type = JobSchedule::selectRaw('type, count(*) as count')
            ->groupBy('type')
            ->get();

        $jobs_by_status = [
            'scheduled' => $scheduled_jobs,
            'in_progress' => $in_progress_jobs,
            'completed' => $completed_jobs,
            'cancelled' => $cancelled_jobs
        ];

        return view('operational.dashboard', compact(
            'total_jobs',
            'scheduled_jobs',
            'in_progress_jobs',
            'completed_jobs',
            'cancelled_jobs',
            'today_jobs',
            'this_week_jobs',
            'recent_jobs',
            'jobs_by_type',
            'jobs_by_status'
        ));
    }

    /**
     * Report force majeure for a job schedule
     */
    public function reportForceMajeure(Request $request, $id)
    {
        $request->validate([
            'force_majeure_status' => 'required|in:technician_unavailable,material_shortage,weather,emergency,equipment_failure,other',
            'force_majeure_reason' => 'required|string|max:1000',
            'material_status' => 'nullable|in:none,pending_return,returned,lost,damaged',
            'material_return_notes' => 'nullable|string|max:500',
            'emergency_contact_name' => 'nullable|string|max:255',
            'emergency_contact_phone' => 'nullable|string|max:20',
            'emergency_notes' => 'nullable|string|max:500',
        ]);

        try {
            $jobSchedule = JobSchedule::findOrFail($id);

            if (!$jobSchedule->canReportForceMajeure()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Cannot report force majeure for this job schedule'
                ], 422);
            }

            $jobSchedule->reportForceMajeure(
                $request->force_majeure_status,
                $request->force_majeure_reason,
                Auth::id()
            );

            // Update additional fields
            $jobSchedule->update([
                'material_status' => $request->material_status ?? 'none',
                'material_return_notes' => $request->material_return_notes,
                'emergency_contact_name' => $request->emergency_contact_name,
                'emergency_contact_phone' => $request->emergency_contact_phone,
                'emergency_notes' => $request->emergency_notes,
            ]);

            // Create material return issue if needed
            if ($request->material_status === 'pending_return') {
                $this->createMaterialReturnIssue($jobSchedule);
            }

            // Send notifications
            $this->sendForceMajeureNotifications($jobSchedule);

            return response()->json([
                'status' => 'success',
                'message' => 'Force majeure reported successfully',
                'data' => $jobSchedule->load(['assignedTechnician', 'backupTechnician'])
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Error reporting force majeure: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Reassign job to backup technician
     */
    public function reassignToBackupTechnician(Request $request, $id)
    {
        $request->validate([
            'backup_technician_id' => 'required|exists:users,id',
            'reassignment_notes' => 'nullable|string|max:500',
        ]);

        try {
            $jobSchedule = JobSchedule::findOrFail($id);

            if (!$jobSchedule->canReassign()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Cannot reassign this job schedule'
                ], 422);
            }

            $jobSchedule->reassignToBackupTechnician(
                $request->backup_technician_id,
                Auth::id()
            );

            // Update reassignment notes
            if ($request->reassignment_notes) {
                $jobSchedule->update(['notes' => $request->reassignment_notes]);
            }

            // Send reassignment notifications
            $this->sendReassignmentNotifications($jobSchedule);

            return response()->json([
                'status' => 'success',
                'message' => 'Job reassigned successfully',
                'data' => $jobSchedule->load(['assignedTechnician', 'backupTechnician'])
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Error reassigning job: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Reschedule job
     */
    public function rescheduleJob(Request $request, $id)
    {
        $request->validate([
            'reschedule_date' => 'required|date|after:today',
            'reschedule_time' => 'nullable|date_format:H:i',
            'reschedule_reason' => 'required|string|max:500',
        ]);

        try {
            $jobSchedule = JobSchedule::findOrFail($id);

            if (!$jobSchedule->canReschedule()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Cannot reschedule this job schedule'
                ], 422);
            }

            $jobSchedule->rescheduleJob(
                $request->reschedule_date,
                $request->reschedule_time,
                $request->reschedule_reason,
                Auth::id()
            );

            // Send reschedule notifications
            $this->sendRescheduleNotifications($jobSchedule);

            return response()->json([
                'status' => 'success',
                'message' => 'Job rescheduled successfully',
                'data' => $jobSchedule
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Error rescheduling job: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Handle material return
     */
    public function handleMaterialReturn(Request $request, $id)
    {
        $request->validate([
            'material_status' => 'required|in:returned,lost,damaged',
            'material_return_notes' => 'nullable|string|max:500',
        ]);

        try {
            $jobSchedule = JobSchedule::findOrFail($id);

            $jobSchedule->handleMaterialReturn(
                $request->material_status,
                $request->material_return_notes,
                Auth::id()
            );

            return response()->json([
                'status' => 'success',
                'message' => 'Material return handled successfully',
                'data' => $jobSchedule
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Error handling material return: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Resolve force majeure
     */
    public function resolveForceMajeure(Request $request, $id)
    {
        $request->validate([
            'resolution_notes' => 'nullable|string|max:500',
        ]);

        try {
            $jobSchedule = JobSchedule::findOrFail($id);

            $jobSchedule->resolveForceMajeure(
                $request->resolution_notes,
                Auth::id()
            );

            return response()->json([
                'status' => 'success',
                'message' => 'Force majeure resolved successfully',
                'data' => $jobSchedule
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Error resolving force majeure: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get force majeure statistics
     */
    public function getForceMajeureStats()
    {
        try {
            $stats = [
                'total_force_majeure' => JobSchedule::forceMajeure()->count(),
                'technician_unavailable' => JobSchedule::byForceMajeureStatus('technician_unavailable')->count(),
                'material_shortage' => JobSchedule::byForceMajeureStatus('material_shortage')->count(),
                'weather' => JobSchedule::byForceMajeureStatus('weather')->count(),
                'emergency' => JobSchedule::byForceMajeureStatus('emergency')->count(),
                'equipment_failure' => JobSchedule::byForceMajeureStatus('equipment_failure')->count(),
                'other' => JobSchedule::byForceMajeureStatus('other')->count(),
                'pending_resolution' => JobSchedule::pendingResolution()->count(),
                'resolved_count' => JobSchedule::where('resolution_status', 'resolved')->count(),
                'escalated_count' => JobSchedule::where('resolution_status', 'escalated')->count(),
                'resolved_today' => JobSchedule::where('resolution_status', 'resolved')
                    ->whereDate('resolved_at', today())->count(),
            ];

            return response()->json([
                'status' => 'success',
                'data' => $stats
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Error getting force majeure statistics: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * STUDY CASE B1: Create material return for a room
     */
    public function createMaterialReturn(Request $request, JobSchedule $jobSchedule, $roomId)
    {
        $request->validate([
            'return_reason' => 'nullable|string|max:1000',
            'return_reason_category' => 'nullable|in:slow_moving,near_expired,customer_need_changed,damaged,other',
            'return_date' => 'nullable|date',
            'warehouse_id' => 'nullable|exists:warehouses,id',
            'notes' => 'nullable|string|max:1000',
            'items' => 'nullable|array',
        ]);

        try {
            DB::beginTransaction();

            // MOM: Determine sibling job IDs (same JA + Building + Type) for validation
            $siblingJobIds = [$jobSchedule->id];
            if ($jobSchedule->job_advice_id) {
                $siblingJobIds = \App\Models\JobSchedule::where('job_advice_id', $jobSchedule->job_advice_id)
                    ->where('building_id', $jobSchedule->building_id)
                    ->where('type', $jobSchedule->type)
                    ->pluck('id')
                    ->toArray();
            }

            // Find job schedule room in current job OR siblings
            $jobScheduleRoom = \App\Models\JobScheduleRoom::whereIn('job_schedule_id', $siblingJobIds)
                ->where('id', $roomId)
                ->firstOrFail();

            // Use the ACTUAL job schedule from the room for subsequent logic
            $actualJobSchedule = $jobScheduleRoom->jobSchedule;

            if (in_array($actualJobSchedule->status, ['done_job', 'completed', 'selesai'], true)) {
                DB::rollBack();
                return response()->json([
                    'status' => 'error',
                    'message' => 'Material return tidak bisa dibuat karena job sudah Done BA/Completed. Lakukan unpost BA terlebih dahulu jika memang perlu return material.',
                ], 422);
            }

            if ($jobScheduleRoom->status === \App\Models\JobScheduleRoom::STATUS_COMPLETED) {
                DB::rollBack();
                return response()->json([
                    'status' => 'error',
                    'message' => 'Material return tidak bisa dibuat untuk room yang sudah completed karena material/SN dianggap sudah terpakai.',
                ], 422);
            }

            if ($jobScheduleRoom->material_return_id) {
                DB::rollBack();
                return response()->json([
                    'status' => 'error',
                    'message' => 'Material return untuk room ini sudah pernah dibuat.',
                ], 422);
            }

            $roomName = trim(strtolower($jobScheduleRoom->room_name));

            // Guard: partial-completion (technician left job mid-way) auto-creates its own
            // MaterialReturn + InventoryReceiving for a room's items (see
            // JobWebCompletionService::processPartialCompletionMaterialReturnItems). That
            // path never sets jobScheduleRoom->material_return_id, so the check above
            // misses it. Creating a second, manual return for the same room here would
            // double-credit stock once both this return AND the pending Inventory
            // Receiving get completed/finalized.
            $partialCompletionReturn = \App\Models\MaterialReturn::whereIn('job_schedule_id', $siblingJobIds)
                ->whereIn('status', [
                    \App\Models\MaterialReturn::STATUS_PENDING,
                    \App\Models\MaterialReturn::STATUS_APPROVED,
                ])
                ->where('notes', 'like', '%(Pekerjaan tidak selesai)%')
                ->whereHas('items', function ($q) use ($roomName) {
                    $q->whereRaw('LOWER(TRIM(room_name)) = ?', [$roomName]);
                })
                ->first();

            if ($partialCompletionReturn) {
                DB::rollBack();
                return response()->json([
                    'status' => 'error',
                    'message' => "Room ini sudah punya auto-return dari partial completion ({$partialCompletionReturn->return_number}), menunggu Inventory Receiving-nya di-finalize oleh gudang. Membuat return manual baru untuk room ini berisiko stok dihitung dobel.",
                ], 422);
            }
            $materialIssues = \App\Models\MaterialIssue::whereHas('jobAssignMaterialIssues.jobAssignSchedule', function ($q) use ($actualJobSchedule) {
                    $q->where('job_schedule_id', $actualJobSchedule->id);
                })
                ->whereNotIn('status', ['cancelled', 'draft'])
                ->with(['items.product', 'warehouse'])
                ->get();

            $returnItems = collect();
            foreach ($materialIssues as $materialIssue) {
                foreach ($materialIssue->items as $item) {
                    if (trim(strtolower((string) $item->room_name)) !== $roomName) {
                        continue;
                    }

                    if (!$item->product || (float) $item->quantity <= 0) {
                        continue;
                    }

                    $returnItems->push([
                        'material_issue' => $materialIssue,
                        'item' => $item,
                    ]);
                }
            }

            if ($returnItems->isEmpty()) {
                DB::rollBack();
                return response()->json([
                    'status' => 'error',
                    'message' => 'Tidak ada material issue item untuk room ini yang bisa direturn.',
                ], 422);
            }

            // Material goes back to the warehouse it was issued from (a branch can
            // run several). An explicit warehouse_id is honoured when it is active
            // and in the job's branch; the Gudang Default is only the last resort.
            $issueWarehouseId = $returnItems->first()['material_issue']->warehouse_id;
            $issueWarehouse = $issueWarehouseId ? \App\Models\Warehouse::find($issueWarehouseId) : null;
            $branchId = $actualJobSchedule->building?->branch_id ?? $issueWarehouse?->branch_id;
            $warehouseId = collect([$request->warehouse_id, $issueWarehouseId])
                ->filter()
                ->map(fn ($id) => \App\Models\Warehouse::where('id', $id)->where('is_active', true)->first())
                ->first(fn ($warehouse) => $warehouse && (! $branchId || (int) $warehouse->branch_id === (int) $branchId))
                ?->id;
            $warehouseId = $warehouseId ?: app(\App\Services\Warehouse\BranchWarehouseResolver::class)
                ->resolveDefaultForBranch($branchId)
                ->id;
            if (!$warehouseId) {
                DB::rollBack();
                return response()->json([
                    'status' => 'error',
                    'message' => 'Warehouse material return tidak dapat ditentukan dari material issue.',
                ], 422);
            }

            // Generate return number using DocumentNumberService with ADS-RTR code
            $returnNumber = \App\Models\MaterialReturn::generateReturnNumber($actualJobSchedule->id, $actualJobSchedule->building_id);

            // Get team from actual job assign schedule
            $team = null;
            $jobAssignSchedule = $actualJobSchedule->jobAssignSchedules()->first();
            if ($jobAssignSchedule) {
                $team = $jobAssignSchedule->team;
            }

            // Create material return linked to ACTUAL job
            $materialReturn = \App\Models\MaterialReturn::create([
                'return_number' => $returnNumber,
                'job_schedule_id' => $actualJobSchedule->id,
                'job_schedule_room_id' => $jobScheduleRoom->id,
                'job_advice_room_id' => $jobScheduleRoom->job_advice_room_id,
                'warehouse_id' => $warehouseId,
                'team_id' => $team ? $team->id : null,
                'status' => \App\Models\MaterialReturn::STATUS_PENDING,
                'return_date' => $request->return_date ?: now()->toDateString(),
                'return_reason' => $request->return_reason ?: 'Auto return semua material issue untuk room',
                'return_reason_category' => $request->return_reason_category ?: $this->inferMaterialReturnReasonCategory($request->return_reason),
                'notes' => $request->notes,
                'created_by' => Auth::id(),
                'updated_by' => Auth::id(),
            ]);

            // Create material return items from DB only. Request item edits are ignored.
            foreach ($returnItems as $returnItem) {
                $item = $returnItem['item'];
                $product = $item->product;
                if (!$product) continue;

                \App\Models\MaterialReturnItem::create([
                    'material_return_id' => $materialReturn->id,
                    'material_issue_item_id' => $item->id,
                    'product_id' => $product->id,
                    'room_name' => $jobScheduleRoom->room_name,
                    'room_id' => $jobScheduleRoom->room_id,
                    'quantity' => $item->quantity,
                    'convert' => $item->convert ?? 1,
                    'bom_quantity' => $item->bom_quantity ?? 0,
                    'unit_price' => $product->last_unit_price ?? 0,
                    'total_price' => ($product->last_unit_price ?? 0) * ($item->quantity ?? 0),
                    'return_reason' => $request->return_reason ?: 'Auto return semua material issue untuk room',
                    'notes' => 'Auto-created from Material Issue Item #' . $item->id,
                    'created_by' => Auth::id(),
                    'updated_by' => Auth::id(),
                ]);
            }

            // Update job schedule room material return status
            $jobScheduleRoom->update([
                'material_return_status' => \App\Models\JobScheduleRoom::MATERIAL_RETURN_PENDING,
                'material_return_id' => $materialReturn->id,
                'updated_by' => Auth::id(),
            ]);

            DB::commit();

            \Log::info("✅ STUDY CASE B1: Created material return {$returnNumber} for Room {$jobScheduleRoom->room_name} in JobSchedule {$jobSchedule->job_number}");

            return response()->json([
                'status' => 'success',
                'message' => 'Material return created successfully.',
                'data' => $materialReturn->load(['items.product', 'warehouse', 'team'])
            ]);

        } catch (\Exception $e) {
            DB::rollback();
            \Log::error("❌ STUDY CASE B1: Failed to create material return: " . $e->getMessage());
            
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to create material return: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Run the post-completion automation for a JobSchedule moving into a
     * completion status (done_job/completed/suspend/dpf/cancelled).
     *
     * Extracted verbatim from update() so the web "Done Job with BA" path
     * (completeWithBa) reuses the EXACT same downstream automation — sibling
     * propagation, material finalization, unit-on-wall, remove-job/remove-free
     * generation, follow-up service schedules, and auto-invoice — instead of
     * maintaining a second, divergent copy of the state machine.
     */
    private function runCompletionAutomation(JobSchedule $jobSchedule, string $status, array $completionMeta = []): void
    {
        // MOM13: completed, done_job, suspend (selesai tanpa tagih), dpf (selesai tetap tagih)
        $completionStatuses = ['done_job', 'completed', 'suspend', 'dpf', 'cancelled'];

        if (!in_array($status, $completionStatuses)) {
            return;
        }

        // [FIX BUG 1] Propagate completion status to ALL sibling JobSchedules
        $schedulesToComplete = collect([$jobSchedule]);
        if (in_array($status, ['completed', 'done_job']) && $jobSchedule->job_number) {
            $siblings = \App\Models\JobSchedule::where('job_number', $jobSchedule->job_number)
                ->where('id', '!=', $jobSchedule->id)
                ->whereNotIn('status', $completionStatuses)
                ->get();

            foreach ($siblings as $sibling) {
                $siblingValidation = $this->validateWebCompletionTransition($sibling, $status);
                if ($siblingValidation !== true) {
                    \Log::warning('Skipping sibling completion propagation because status flow is not ready', [
                        'job_schedule_id' => $sibling->id,
                        'job_number' => $sibling->job_number,
                        'current_status' => $sibling->status,
                        'target_status' => $status,
                        'reason' => $siblingValidation['message'] ?? null,
                    ]);
                    continue;
                }

                $siblingUpdates = ['status' => $status, 'updated_by' => Auth::id()];
                if (isset($completionMeta['ba_date'])) $siblingUpdates['ba_date'] = $completionMeta['ba_date'];
                if (isset($completionMeta['ba_number'])) $siblingUpdates['ba_number'] = $completionMeta['ba_number'];
                if (isset($completionMeta['completed_at'])) $siblingUpdates['completed_at'] = $completionMeta['completed_at'];

                $this->completeScheduleRoomsFromWeb($sibling);
                $sibling->update($siblingUpdates);
                $schedulesToComplete->push($sibling);
            }
        }

        // Process Auto-Execution Logic securely for all completed schedules
        $jobAdvice = $jobSchedule->jobAdvice;

        if ($jobAdvice) {
            // AUTO-GENERATE INVOICE when job status changes to completion statuses (Berdasarkan BRD)
            // MOM8: Skip invoice untuk install free/trial job
            // MOM13: completed, done_job, dpf trigger invoice. suspend = no invoice
            $invoiceTriggerStatuses = ['completed', 'done_job', 'dpf']; // Suspend TIDAK trigger invoice
            if (in_array($status, $invoiceTriggerStatuses)) {
                if ($jobAdvice->contract_id) {
                    // Check if this is install free/trial job
                    $isInstallFreeOrTrial = $this->isInstallFreeOrTrial($jobSchedule, $jobAdvice);

                    if (!$isInstallFreeOrTrial) {
                        $this->triggerAutoInvoiceGeneration($jobAdvice->contract_id);
                    }
                }
            }

            // Process Invoice & Remove Job generation for every completed schedule.
            // The Remove Free generator is idempotent per JobAdviceRoom, so do not stop
            // after the first IF room: grouped/web completions can finish multiple IFs.

            foreach ($schedulesToComplete as $completedSchedule) {
                $completedSchedule->refresh();
                app(\App\Services\Operational\JobMaterialCompletionService::class)
                    ->finalizeForCompletedJob($completedSchedule);

                // AUTO-CREATE UNIT ON WALL (Runs per room / JobSchedule)
                $unitOnWallCreated = false;
                $installTypes = ['install', 'Install', 'Install Free', 'install_free', 'service', 'Service', 'change', 'change_rental', 'change rental'];
                if (in_array($completedSchedule->type, $installTypes) && $completedSchedule->areAllRoomsCompleted()) {
                    $unitOnWallCreated = $this->autoCreateUnitOnWall($completedSchedule, $jobAdvice);
                }

                if ($jobAdvice && in_array(strtolower((string) $completedSchedule->type), ['install'], true)) {
                    $this->generateUnitOnlyCheckSchedulesAfterInstall($completedSchedule, $jobAdvice);
                }

                // AUTO-CREATE REMOVE JOB only if Unit On Wall was successfully created
                if (in_array($completedSchedule->type, $installTypes) && $jobAdvice && $jobAdvice->remove_date && $this->installFreeNeedsRemoveFree($completedSchedule, $jobAdvice, (bool) $unitOnWallCreated)) {
                    $isInstallFree = false;
                    if ($jobAdvice && $jobAdvice->type) {
                        $jaTypeLower = strtolower(trim($jobAdvice->type));
                        $isInstallFree = ($jaTypeLower === 'install_free' || $jaTypeLower === 'install free');
                    }

                    if ($isInstallFree) {
                        // Generate per completed room, not per JA. A previous room may already
                        // have its remove job while another room finishes later.
                        $jobAdviceController = new \App\Http\Controllers\Marketing\JobAdviceController();
                        $jobAdviceController->generateRemoveFreeSchedule($jobAdvice, $completedSchedule);
                    }
                }

                // MOM13: When the FIRST service/check completes, generate ALL remaining
                // periods at once. Standalone Service JAs create their first job as
                // service_routine, so include it alongside service/service_first.
                if (in_array(strtolower((string) $completedSchedule->type), ['service', 'service_first', 'service_routine'], true)) {
                    $this->generateFollowUpServiceSchedules($completedSchedule, $jobAdvice);
                    $this->checkAndCreateRemoveJobAfterAllServicesComplete($completedSchedule, $jobAdvice);
                    $this->autoUpdateUnitOnWallLastServiceDate($completedSchedule, $jobAdvice);
                }

                // Ganti Rental: move the contract + remaining service periods onto the new
                // rental and raise the RV job that returns the replaced unit. No-ops for
                // every other job type.
                app(\App\Services\Operational\ChangeRentalCompletionService::class)
                    ->handleCompletedJob($completedSchedule, $jobAdvice);

                // Extra: raise the standalone invoice for a "With Invoicing: Yes" Extra job.
                // No-ops for every other job type.
                app(\App\Services\Operational\ExtraJobInvoiceService::class)
                    ->handleCompletedJob($completedSchedule, $jobAdvice);
            }

            // AUTO-REMOVE/HIDE UNIT ON WALL when remove job (Return) is completed
            // "ketika remove job sudah selesai, unit on wall akan otomatis ter-hide/removed"
            $removeTypes = ['remove', 'remove_free', 'remove free'];
            if (
                in_array(strtolower($jobSchedule->type), $removeTypes, true)
                && in_array($status, ['completed', 'done_job'], true)
            ) {
                $this->autoRemoveUnitOnWall($jobSchedule, $jobAdvice);

                // MOM8: Skip invoice untuk remove job dari install free/trial
                // Check if the original install job was install free/trial
                $isInstallFreeOrTrial = $this->isRemoveJobFromInstallFree($jobSchedule, $jobAdvice);

                if ($jobAdvice->contract_id && !$isInstallFreeOrTrial) {
                    $this->triggerAutoInvoiceGeneration($jobAdvice->contract_id);
                }
            } else if ($jobAdvice->contract_id) {
                // MOM15: Real-time Invoice Trigger for Service Jobs
                // If this job is part of a contract, check if this completion triggers an invoice
                // (i.e., if this was the last job needed for the billing period)
                try {
                    $invoiceService = app(\App\Services\Finance\InvoiceGenerationService::class);
                    $invoiceService->attemptAutoInvoiceForContract($jobAdvice->contract_id);
                } catch (\Exception $e) {
                    \Log::error("Failed to trigger real-time invoice check: " . $e->getMessage());
                }
            }
        }
    }

    /**
     * Complete a room manual via web interface
     */
    /**
     * Web fallback: the unit serials a room needs before "Upload Foto & Done", as
     * the APK computes them (see Api\Mobile\JobController::webRoomUnitRequirement).
     */
    public function roomUnitContext(JobSchedule $jobSchedule, $roomId)
    {
        $jobScheduleRoom = \App\Models\JobScheduleRoom::findOrFail($roomId);

        if ((int) $jobScheduleRoom->job_schedule_id !== (int) $jobSchedule->id) {
            return response()->json([
                'status' => 'error',
                'message' => 'Room ini tidak terhubung dengan job schedule yang sedang dibuka.',
            ], 422);
        }

        $requirement = app(\App\Http\Controllers\Api\Mobile\JobController::class)
            ->webRoomUnitRequirement($jobSchedule, $jobScheduleRoom);

        return response()->json([
            'status' => 'success',
            'data' => $requirement + [
                'room_name' => $jobScheduleRoom->room_name,
                'requires_device_settings' => $this->webJobRequiresDeviceSettings($jobSchedule),
            ],
        ]);
    }

    /**
     * Whether the technician records refill + aroma schedule data for this job's
     * units - same rule as the APK unit dialog (_requiresDeviceSettingData):
     * service/CSR and Install Free yes; IR, Job Check, Remove, Extra, Complain no.
     */
    private function webJobRequiresDeviceSettings(JobSchedule $jobSchedule): bool
    {
        $type = strtolower(trim(str_replace('-', '_', (string) $jobSchedule->type)));

        if ($jobSchedule->display_type === 'Job Check' || str_contains($type, 'check')) {
            return false;
        }

        return in_array($type, [
            'service', 'servis', 'service_first', 'service_routine', 'service_free', 'csr',
            'customer_service_report', 'change_rental', 'change_unit', 'change', 'ganti_rental', 'ganti_unit',
            'install_free', 'installation_free', 'install_gratis', 'if',
        ], true);
    }

    public function completeRoomManual(Request $request, JobSchedule $jobSchedule, $roomId)
    {
        $request->validate([
            'before_photos' => 'nullable|array',
            'before_photos.*' => 'image|max:5120', // 5MB per photo
            'after_photos' => 'nullable|array',
            'after_photos.*' => 'image|max:5120',
            'notes' => 'nullable|string',
            // Unit serials typed/scanned in the Done dialog (mirror the APK unit scan).
            'units' => 'nullable|array',
            'units.*.mac' => 'nullable|string|max:255',
            'units.*.device_type' => 'nullable|string|max:255',
            'units.*.device_name' => 'nullable|string|max:255',
            'units.*.unit_on_wall_id' => 'nullable|integer',
            // JSON (multipart form): refill + aroma schedule for the room's units.
            'device_snapshot' => 'nullable|string',
        ]);

        try {
            DB::beginTransaction();

            $jobScheduleRoom = \App\Models\JobScheduleRoom::findOrFail($roomId);

            $roomCompletionValidation = $this->validateWebRoomCompletion($jobSchedule);
            if ($roomCompletionValidation !== true) {
                DB::rollBack();
                return response()->json($roomCompletionValidation, 422);
            }

            if ((int) $jobScheduleRoom->job_schedule_id !== (int) $jobSchedule->id) {
                DB::rollBack();
                return response()->json([
                    'status' => 'error',
                    'message' => 'Room ini tidak terhubung dengan job schedule yang sedang dibuka.',
                ], 422);
            }

            // MOM 19 Nov 2026 p6: room kontrak yang di-SUSPEND tidak boleh dikerjakan dari web.
            $suspensions = app(\App\Services\Operational\ContractRoomSuspensionService::class);
            if ($suspensions->isJobScheduleRoomSuspended($jobScheduleRoom, $jobSchedule)) {
                DB::rollBack();
                return response()->json([
                    'status' => 'error',
                    'message' => $suspensions->roomBlockMessage($jobScheduleRoom->room?->room_name),
                ], 423);
            }

            // QA 25 Nov 2026: foto Before/After bertanda wajib di form Done room, tetapi room tetap
            // bisa selesai tanpa foto dari web. Aturannya disamakan dengan APK (completeRoom):
            // tiap jenis foto wajib ada, baru diunggah atau sudah tersimpan untuk room ini.
            $hasPhotoType = fn (string $type) => \App\Models\JobPhoto::where('job_schedule_room_id', $jobScheduleRoom->id)
                ->where('photo_type', $type)
                ->exists();
            if ((! $request->hasFile('before_photos') && ! $hasPhotoType('Before Work'))
                || (! $request->hasFile('after_photos') && ! $hasPhotoType('After Work'))) {
                DB::rollBack();

                return response()->json([
                    'status' => 'error',
                    'message' => 'Foto sebelum dan sesudah pengerjaan wajib diupload untuk menyelesaikan room.',
                ], 422);
            }

            $webCompletion = app(\App\Services\Operational\JobWebCompletionService::class);
            $deviceSnapshot = json_decode((string) $request->input('device_snapshot', ''), true);
            $deviceSnapshot = is_array($deviceSnapshot) && $this->webJobRequiresDeviceSettings($jobSchedule)
                ? $deviceSnapshot
                : [];

            foreach ((array) $request->input('units', []) as $unit) {
                $mac = trim((string) ($unit['mac'] ?? ''));
                if ($mac === '' || !$jobScheduleRoom->job_advice_room_id) {
                    continue;
                }

                $saved = $webCompletion->saveScannedUnit(
                    $jobSchedule,
                    (int) $jobScheduleRoom->job_advice_room_id,
                    $mac,
                    trim((string) ($unit['device_type'] ?? '')) ?: '-',
                    ($unit['device_name'] ?? null) ?: null,
                    $deviceSnapshot,
                    $request->input('notes') ?: null,
                    Auth::id(),
                    isset($unit['unit_on_wall_id']) ? (int) $unit['unit_on_wall_id'] : null
                );

                if (!$saved['ok']) {
                    DB::rollBack();
                    return response()->json(['status' => 'error', 'message' => $saved['message']], $saved['code']);
                }
            }

            // Same gate as APK completeRoom: every unit of the room needs its SN.
            if ($jobScheduleRoom->status !== \App\Models\JobScheduleRoom::STATUS_COMPLETED) {
                $missingUnits = app(\App\Http\Controllers\Api\Mobile\JobController::class)
                    ->webRoomMissingUnitSerials($jobSchedule, $jobScheduleRoom);

                if (!empty($missingUnits)) {
                    DB::rollBack();
                    return response()->json([
                        'status' => 'error',
                        'code' => 'MISSING_UNIT_SERIAL_NUMBER',
                        'message' => 'SN unit di ruangan ini belum lengkap: ' . implode(', ', $missingUnits)
                            . '. Isi / scan SN unit sebelum menyelesaikan ruangan.',
                    ], 422);
                }
            }

            // Persist before/after work photos (mirrors mobile completeRoom)
            app(\App\Services\Operational\JobWebCompletionService::class)->completeRoomWithPhotos(
                $jobSchedule,
                $jobScheduleRoom,
                $request->file('before_photos') ?? [],
                $request->file('after_photos') ?? [],
                Auth::id()
            );

            // Mark as completed using existing model method
            $jobScheduleRoom->markAsCompleted(Auth::id(), $request->input('notes') ?: 'Completed manually via web admin', \App\Models\JobScheduleRoom::SOURCE_WEB);

            // Item 21: baris ruangan dengan 2+ rental di pivot - buat baris per rental seperti APK,
            // selesaikan bersama, dan beri foto before/after yang sama supaya tampil per rental.
            $webCompletion->completeRentalRowsWithParent(
                $jobScheduleRoom,
                app(\App\Http\Controllers\Api\Mobile\JobController::class)->webRentalScheduleRoomsFor($jobSchedule, $jobScheduleRoom),
                Auth::id(),
                $request->input('notes') ?: 'Completed manually via web admin'
            );

            // Optional: Check if all rooms are now completed and update job schedule status
            if ($jobSchedule->areAllRoomsCompleted()) {
                if (!in_array($jobSchedule->status, ['done_job', 'completed', 'selesai', 'teknisi_selesai_pengerjaan'])) {
                    $jobSchedule->status = 'teknisi_selesai_pengerjaan';
                    $jobSchedule->updated_by = Auth::id();
                    $jobSchedule->save();
                    \Log::info("JobSchedule {$jobSchedule->job_number} automagically moved to teknisi_selesai_pengerjaan via manual room completion");
                }
            }

            DB::commit();

            // UAT 24 Nov 2026: room yang complete langsung tercatat di Unit On Wall.
            $this->createUnitOnWallForCompletedRooms($jobSchedule);

            return response()->json([
                'status' => 'success',
                'message' => 'Room status updated to Completed'
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error("Error manual completing room {$roomId}: " . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update room: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Web fallback (APK error): finish a job with Berita Acara from the dashboard.
     *
     * Replicates the mobile verifyJob() full-completion path — captures PIC name,
     * signature, and PIC/work photos, creates the JobReport, stamps BA date/number,
     * moves the job to done_job, then runs the SAME runCompletionAutomation() the
     * "Done Job" button uses. Requires all rooms completed with before/after photos
     * (the same readiness invariant as mobile).
     */
    public function completeWithBa(Request $request, JobSchedule $jobSchedule)
    {
        $validator = Validator::make($request->all(), [
            'pic_name' => 'required|string|max:255',
            'pic_position' => 'nullable|string|max:255',
            'signature' => 'nullable|string', // base64 data URI
            'pic_photo' => 'nullable|image|max:5120',
            'photos' => 'nullable|array',
            'photos.*' => 'image|max:5120',
            'notes' => 'nullable|string',
            'cannot_complete_all_rooms' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors(),
            ], 422);
        }

        if ($jobSchedule->status === 'undone') {
            return response()->json([
                'status' => 'error',
                'message' => 'Job sedang dalam proses koreksi BA Date oleh admin dan tidak dapat diselesaikan.',
            ], 423);
        }

        // Same status-flow gate as the "Done Job" button.
        $transitionValidation = $this->validateWebCompletionTransition($jobSchedule, 'done_job');
        if ($transitionValidation !== true) {
            return response()->json($transitionValidation, 422);
        }

        // "Tidak dapat menyelesaikan semua ruangan" mirrors the mobile checkbox
        // (verifyJob's cannot_complete_all_rooms): skip the all-rooms-completed
        // gate and route incomplete rooms into a follow-up job instead of done_job.
        $cannotCompleteAllRooms = $request->boolean('cannot_complete_all_rooms');

        // Readiness: all rooms must be completed before BA can be issued (mirrors
        // mobile validateJobReadyForMobileCompletion for the full path) — unless
        // the technician/operator explicitly flagged the job as not fully done.
        if (!$cannotCompleteAllRooms && !$jobSchedule->areAllRoomsCompleted()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Semua ruangan harus berstatus selesai (lengkap dengan foto before/after) sebelum BA dapat dibuat. Atau centang "Tidak dapat menyelesaikan semua ruangan" jika sebagian pekerjaan belum selesai.',
            ], 422);
        }

        // Unit SN readiness, same check as mobile verifyJob before BA.
        if (!$cannotCompleteAllRooms) {
            $missingUnitScans = app(\App\Http\Controllers\Api\Mobile\JobController::class)
                ->webJobMissingUnitScanMessages($jobSchedule);

            if (!empty($missingUnitScans)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Masih ada rental unit yang belum diinput SN-nya: '
                        . implode('; ', $missingUnitScans)
                        . '. Isi SN lewat tombol "Set Unit & Jadwal Aroma" di tab Serial Numbers sebelum membuat BA.',
                ], 422);
            }
        }

        // PIC photo + signature are mandatory (mirrors verifyJob:4046-4053),
        // allowing already-saved values from a prior partial submission.
        $savedPic = app(\App\Services\Operational\JobWebCompletionService::class)->savedVisitPic($jobSchedule);
        $hasPicPhoto = $request->hasFile('pic_photo') || !empty($savedPic?->photo_pic);
        $hasSignature = $request->filled('signature') || !empty($savedPic?->signature_file) || !empty($savedPic?->signature_data);

        if (!$hasPicPhoto || !$hasSignature) {
            return response()->json([
                'status' => 'error',
                'message' => 'Foto PIC dan tanda tangan wajib diisi sebelum BA dapat disimpan.',
            ], 422);
        }

        try {
            DB::beginTransaction();

            $service = app(\App\Services\Operational\JobWebCompletionService::class);
            $meta = $service->finalizeWithBa($jobSchedule, [
                'pic_name' => $request->input('pic_name'),
                'pic_position' => $request->input('pic_position'),
                'notes' => $request->input('notes'),
                'signature_base64' => $request->input('signature'),
                'pic_photo' => $request->file('pic_photo'),
                'work_photos' => $request->file('photos') ?? [],
            ], Auth::id());

            if ($cannotCompleteAllRooms) {
                // Leave incomplete rooms as-is; move them into a follow-up job
                // instead of forcing them to "completed" (mirrors mobile verifyJob's
                // cannot_complete_all_rooms branch, see JobController::handleCannotCompleteAllRooms).
                $service->handlePartialCompletion($jobSchedule, now(), Auth::id());
                $jobSchedule->save();

                // Job sekunjungan yang ruangannya sudah selesai semua tetap ditutup dengan BA ini (sama seperti APK).
                $finishedJob = app(\App\Http\Controllers\Api\Mobile\JobController::class)
                    ->finishedScheduleAfterPartialCompletion($jobSchedule);

                if (!$finishedJob) {
                    DB::commit();

                    return response()->json([
                        'status' => 'success',
                        'message' => 'Job ditandai meninggalkan lokasi dengan Berita Acara. Room yang belum selesai dipindahkan ke Job baru (outstanding).',
                        'data' => [
                            'ba_number' => $meta['ba_number'] ?? null,
                            'ba_date' => $meta['ba_date'] ?? null,
                        ],
                    ]);
                }

                $service->shareVisitReportWithSiblings($jobSchedule, [$finishedJob], Auth::id());
                $finishedJob->fill(array_filter($meta));
                $jobSchedule = $finishedJob;
            }

            // Move to done_job + propagate via the shared automation (single state machine).
            $this->completeScheduleRoomsFromWeb($jobSchedule);
            $jobSchedule->status = 'done_job';
            $jobSchedule->updated_by = Auth::id();
            $jobSchedule->save();

            $this->runCompletionAutomation($jobSchedule, 'done_job', $meta);

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Job berhasil diselesaikan dengan Berita Acara.',
                'data' => [
                    'ba_number' => $meta['ba_number'] ?? null,
                    'ba_date' => $meta['ba_date'] ?? null,
                ],
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            \Log::error("completeWithBa failed for job {$jobSchedule->id}: " . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);
            return response()->json([
                'status' => 'error',
                'message' => 'Gagal menyelesaikan job: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Web fallback (Phase 2): record technician arrival from the dashboard.
     */
    public function arrivedAtLocationWeb(Request $request, JobSchedule $jobSchedule)
    {
        $request->validate([
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'notes' => 'nullable|string',
        ]);

        if ($jobSchedule->status === 'undone') {
            return response()->json(['status' => 'error', 'message' => 'Job sedang dalam proses koreksi BA Date dan tidak dapat diubah.'], 423);
        }

        if (!$jobSchedule->job_number) {
            return response()->json(['status' => 'error', 'message' => 'Job belum memiliki Nomor JS (belum di-Assign Team). Tidak dapat mencatat Tiba di Lokasi.'], 422);
        }

        // MOM 19 Nov 2026 p6
        if ($suspendReason = app(\App\Services\Operational\ContractRoomSuspensionService::class)->jobBlockReason($jobSchedule, true)) {
            return response()->json(['status' => 'error', 'message' => $suspendReason], 423);
        }

        try {
            DB::beginTransaction();
            $res = app(\App\Services\Operational\JobWebCompletionService::class)
                ->arrivedAtLocation($jobSchedule, $request->input('latitude'), $request->input('longitude'), Auth::id(), $request->input('notes'));
            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Kedatangan teknisi dicatat (Tiba di Lokasi).',
                'data' => $res,
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            \Log::error("arrivedAtLocationWeb failed for job {$jobSchedule->id}: " . $e->getMessage());
            return response()->json(['status' => 'error', 'message' => 'Gagal mencatat kedatangan: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Web fallback (Phase 2): start work from the dashboard.
     */
    public function startWorkWeb(Request $request, JobSchedule $jobSchedule)
    {
        if ($jobSchedule->status === 'undone') {
            return response()->json(['status' => 'error', 'message' => 'Job sedang dalam proses koreksi BA Date dan tidak dapat diubah.'], 423);
        }

        // MOM 19 Nov 2026 p6
        if ($suspendReason = app(\App\Services\Operational\ContractRoomSuspensionService::class)->jobBlockReason($jobSchedule, true)) {
            return response()->json(['status' => 'error', 'message' => $suspendReason], 423);
        }

        try {
            DB::beginTransaction();
            $res = app(\App\Services\Operational\JobWebCompletionService::class)->startWork($jobSchedule, Auth::id());
            if (!$res['ok']) {
                DB::rollBack();
                return response()->json(['status' => 'error', 'message' => $res['message']], 422);
            }
            DB::commit();

            return response()->json(['status' => 'success', 'message' => 'Pekerjaan dimulai (On Progress Teknisi).']);
        } catch (\Throwable $e) {
            DB::rollBack();
            \Log::error("startWorkWeb failed for job {$jobSchedule->id}: " . $e->getMessage());
            return response()->json(['status' => 'error', 'message' => 'Gagal memulai pekerjaan: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Web fallback (Phase 2): leave location from the dashboard.
     */
    public function leaveLocationWeb(Request $request, JobSchedule $jobSchedule)
    {
        $request->validate([
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'notes' => 'nullable|string',
        ]);

        if ($jobSchedule->status === 'undone') {
            return response()->json(['status' => 'error', 'message' => 'Job sedang dalam proses koreksi BA Date dan tidak dapat diubah.'], 423);
        }

        try {
            DB::beginTransaction();
            app(\App\Services\Operational\JobWebCompletionService::class)
                ->leaveLocation($jobSchedule, $request->input('latitude'), $request->input('longitude'), Auth::id(), $request->input('notes'));
            DB::commit();

            return response()->json(['status' => 'success', 'message' => 'Status diubah menjadi Meninggalkan Lokasi.']);
        } catch (\Throwable $e) {
            DB::rollBack();
            \Log::error("leaveLocationWeb failed for job {$jobSchedule->id}: " . $e->getMessage());
            return response()->json(['status' => 'error', 'message' => 'Gagal mencatat meninggalkan lokasi: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Web fallback (Phase 3): confirm materials from the dashboard
     * (mirror mobile confirmMaterials → material_checked + finalize issuings).
     */
    public function confirmMaterialsWeb(Request $request, JobSchedule $jobSchedule)
    {
        $res = app(\App\Services\Operational\JobWebCompletionService::class)
            ->confirmMaterials($jobSchedule, Auth::id());

        return response()->json([
            'status' => $res['ok'] ? 'success' : 'error',
            'message' => $res['message'],
        ], $res['code']);
    }

    /**
     * Web fallback (Phase 3): verify material pickup from the dashboard
     * (mirror mobile verifyMaterials → issuing 'sent', SN on_hand, job barang_diambil).
     */
    public function verifyMaterialsWeb(Request $request, JobSchedule $jobSchedule)
    {
        $res = app(\App\Services\Operational\JobWebCompletionService::class)
            ->verifyMaterials($jobSchedule, Auth::id());

        return response()->json([
            'status' => $res['ok'] ? 'success' : 'error',
            'message' => $res['message'],
        ], $res['code']);
    }

    /**
     * Web fallback (Phase 3): save a selected unit + aroma schedule from the
     * dashboard (mirror mobile saveScannedUnit; DB-record-only, no device push).
     */
    public function saveScannedUnitWeb(Request $request, JobSchedule $jobSchedule)
    {
        $validated = $request->validate([
            'room_id' => 'required|integer',
            'mac' => 'required|string',
            'device_type' => 'required|string',
            'device_name' => 'nullable|string',
            'notes' => 'nullable|string',
            'unit_on_wall_id' => 'nullable|integer',
            'device_snapshot' => 'nullable|array',
            // Old modal shape, still accepted: {start, end, intensity}.
            'schedule' => 'nullable|array',
        ]);

        $snapshot = $validated['device_snapshot'] ?? [];
        if (empty($snapshot['schedule']) && !empty($validated['schedule'])) {
            $snapshot['schedule'] = $validated['schedule'];
        }

        // MOM 19 Nov 2026 p6: room_id = job_advice_rooms.id
        $suspensions = app(\App\Services\Operational\ContractRoomSuspensionService::class);
        $suspendRoom = \App\Models\JobAdviceRoom::find((int) $validated['room_id']);
        if ($suspendRoom && $suspensions->isJobAdviceRoomSuspended($suspendRoom, $jobSchedule)) {
            return response()->json([
                'status' => 'error',
                'message' => $suspensions->roomBlockMessage($suspendRoom->contractRoom?->room?->room_name),
            ], 423);
        }

        $res = app(\App\Services\Operational\JobWebCompletionService::class)->saveScannedUnit(
            $jobSchedule,
            (int) $validated['room_id'],
            $validated['mac'],
            $validated['device_type'],
            $validated['device_name'] ?? null,
            $snapshot,
            $validated['notes'] ?? null,
            Auth::id(),
            isset($validated['unit_on_wall_id']) ? (int) $validated['unit_on_wall_id'] : null
        );

        return response()->json([
            'status' => $res['ok'] ? 'success' : 'error',
            'message' => $res['message'],
            'data' => ['job_schedule_unit_id' => $res['job_schedule_unit_id']],
        ], $res['code']);
    }

    private function inferMaterialReturnReasonCategory(?string $reason): string
    {
        $text = \Illuminate\Support\Str::lower((string) $reason);

        if (\Illuminate\Support\Str::contains($text, ['slow moving', 'slow-moving', 'tidak laku'])) {
            return 'slow_moving';
        }

        if (\Illuminate\Support\Str::contains($text, ['expired', 'expire', 'kadaluarsa', 'kedaluwarsa'])) {
            return 'near_expired';
        }

        if (\Illuminate\Support\Str::contains($text, ['perubahan kebutuhan', 'kebutuhan customer', 'customer need'])) {
            return 'customer_need_changed';
        }

        if (\Illuminate\Support\Str::contains($text, ['rusak', 'damaged', 'broken'])) {
            return 'damaged';
        }

        return 'other';
    }

    /**
     * Guard: can this material return be forwarded to the central warehouse?
     * Returns true when allowed, otherwise a human-readable error message.
     */
    private function assertReturnCanForwardToCenter(\App\Models\MaterialReturn $materialReturn)
    {
        $center = \App\Models\Warehouse::getCenterWarehouse();
        if (!$center) {
            return 'Belum ada gudang pusat (is_center) yang diset. Set salah satu warehouse sebagai pusat sebelum meneruskan return ke pusat.';
        }

        if (!$materialReturn->warehouse_id) {
            return 'Gudang cabang untuk return ini tidak dapat ditentukan, sehingga tidak bisa diteruskan ke pusat.';
        }

        if ((int) $materialReturn->warehouse_id === (int) $center->id) {
            return 'Return ini sudah berada di gudang pusat, tidak perlu diteruskan.';
        }

        // Safety guard: forwarding a Serial Number-tracked (unit) product to center
        // via InventoryTransfer does not yet move/update the SerialNumber record
        // (warehouse_id, status, location_type) - only WarehouseProduct.quantity.
        // Block until SN movement is implemented, to avoid a unit's SN silently
        // going out of sync with its real warehouse location.
        $hasSerializedItem = $materialReturn->items()
            ->with('product.productCategory', 'product.productType')
            ->get()
            ->contains(fn ($item) => $item->product && $item->product->requiresSerialNumber());

        if ($hasSerializedItem) {
            return 'Return ini mengandung produk ber-Serial Number (unit). Forward ke gudang pusat untuk produk ber-SN belum didukung karena perpindahan SN belum tersinkron otomatis. Gunakan "Simpan di gudang cabang" untuk return ini, atau proses perpindahan SN secara manual.';
        }

        // Goods still queued in a pending Inventory Receiving are physically not back
        // in the branch warehouse yet, so their stock has not been credited. Forwarding
        // them now would ship quantities the branch does not hold.
        $pendingReceiving = $this->findReceivingForReturn($materialReturn);
        if ($pendingReceiving && $pendingReceiving->status === 'pending') {
            $queued = $materialReturn->items()->get()
                ->contains(fn ($item) => $this->findReturnReceivingItem($pendingReceiving, $item) !== null);

            if ($queued) {
                return "Barang return ini masih menunggu penerimaan gudang di Inventory Receiving {$pendingReceiving->receiving_number}. Finalize penerimaan tersebut dulu sebelum meneruskan return ke gudang pusat.";
            }
        }

        return true;
    }

    /**
     * Auto-create a branch -> center InventoryTransfer (status draft) from a
     * completed material return. The transfer starts as draft because the goods
     * are physically still at the branch; the warehouse/center team ships and
     * receives it through the normal InventoryTransfer flow, which is what
     * actually moves stock from the branch to the center warehouse.
     *
     * Returns the created InventoryTransfer, or null when forwarding is not
     * possible (no center warehouse / no branch warehouse / from == to).
     */
    private function createForwardTransferForReturn(\App\Models\MaterialReturn $materialReturn, ?\App\Models\Warehouse $fromWarehouse)
    {
        $center = \App\Models\Warehouse::getCenterWarehouse();
        if (!$center || !$fromWarehouse || (int) $fromWarehouse->id === (int) $center->id) {
            \Log::warning("⚠️ Return {$materialReturn->return_number}: forward-to-center skipped (center/branch warehouse unavailable or identical).");
            return null;
        }

        $transfer = \App\Models\InventoryTransfer::create([
            'from_warehouse_id' => $fromWarehouse->id,
            'to_warehouse_id' => $center->id,
            'transfer_date' => now()->toDateString(),
            'status' => 'draft',
            'source_type' => 'material_return',
            'source_id' => $materialReturn->id,
            'notes' => "Auto dari return material cabang {$materialReturn->return_number} (job {$materialReturn->jobSchedule?->job_number}).",
            'created_by' => Auth::id(),
            'updated_by' => Auth::id(),
        ]);

        foreach ($materialReturn->items as $item) {
            if (!$item->product_id || (float) $item->quantity <= 0) {
                continue;
            }

            \App\Models\InventoryTransferItem::create([
                'inventory_transfer_id' => $transfer->id,
                'master_product_id' => $item->product_id,
                'quantity' => $item->quantity,
                'notes' => "Return item #{$item->id} dari {$materialReturn->return_number}",
                'created_by' => Auth::id(),
                'updated_by' => Auth::id(),
            ]);
        }

        $materialReturn->update(['inventory_transfer_id' => $transfer->id]);

        \Log::info("✅ Return {$materialReturn->return_number}: forward-to-center transfer {$transfer->transfer_number} created (draft) from WH {$fromWarehouse->name} -> WH {$center->name}.");

        return $transfer;
    }

    /**
     * STUDY CASE B1: Approve material return
     */
    public function approveMaterialReturn(Request $request, JobSchedule $jobSchedule, $returnId)
    {
        $user = auth()->user();
        if (!$user->hasPermission('operational.job-schedules.approve-material-return') && 
            !$user->hasPermission('operational.job-schedules.approve-material-return.view') && 
            !$user->hasPermission('operational.job-schedules.approve')) {
             return response()->json([
                 'status' => 'error',
                 'message' => 'Unauthorized. Missing permission to approve material return.'
             ], 403);
        }

        $request->validate([
            'approval_notes' => 'nullable|string|max:1000',
            'disposition' => 'nullable|in:keep_branch,forward_to_center',
        ]);

        try {
            DB::beginTransaction();

            $materialReturn = \App\Models\MaterialReturn::whereIn('job_schedule_id', $this->getMaterialReturnJobScheduleIds($jobSchedule))
                ->where('id', $returnId)
                ->with('warehouse')
                ->firstOrFail();

            if ($materialReturn->status !== \App\Models\MaterialReturn::STATUS_PENDING) {
                DB::rollBack();

                return response()->json([
                    'status' => 'error',
                    'message' => 'Material return can only be approved when status is pending.'
                ], 422);
            }

            // Default to keeping stock at the branch; only forward to center when explicitly chosen.
            $disposition = $request->input('disposition', \App\Models\MaterialReturn::DISPOSITION_KEEP_BRANCH);

            if ($disposition === \App\Models\MaterialReturn::DISPOSITION_FORWARD_TO_CENTER) {
                $forwardCheck = $this->assertReturnCanForwardToCenter($materialReturn);
                if ($forwardCheck !== true) {
                    DB::rollBack();
                    return response()->json([
                        'status' => 'error',
                        'message' => $forwardCheck,
                    ], 422);
                }
            }

            $materialReturn->approve(Auth::id(), $request->approval_notes, $disposition);

            DB::commit();

            \Log::info("✅ STUDY CASE B1: Approved material return {$materialReturn->return_number}");

            return response()->json([
                'status' => 'success',
                'message' => 'Material return approved successfully.',
                'data' => $materialReturn->load(['items.product', 'warehouse', 'team', 'approvedBy'])
            ]);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            DB::rollBack();

            return response()->json([
                'status' => 'error',
                'message' => 'Material return tidak ditemukan untuk job schedule ini.'
            ], 404);
        } catch (\Exception $e) {
            DB::rollback();
            \Log::error("❌ STUDY CASE B1: Failed to approve material return: " . $e->getMessage());
            
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to approve material return: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Reject a pending material return (e.g. a duplicate created alongside an
     * existing partial-completion auto-return for the same room). Uses the
     * pre-existing MaterialReturn::STATUS_REJECTED, which had no route/controller
     * action wiring it up until now.
     */
    public function rejectMaterialReturn(Request $request, JobSchedule $jobSchedule, $returnId)
    {
        $user = auth()->user();
        if (!$user->hasPermission('operational.job-schedules.approve-material-return') &&
            !$user->hasPermission('operational.job-schedules.approve-material-return.view') &&
            !$user->hasPermission('operational.job-schedules.approve')) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized. Missing permission to reject material return.'
            ], 403);
        }

        $request->validate([
            'rejection_reason' => 'nullable|string|max:1000'
        ]);

        try {
            DB::beginTransaction();

            $materialReturn = \App\Models\MaterialReturn::whereIn('job_schedule_id', $this->getMaterialReturnJobScheduleIds($jobSchedule))
                ->where('id', $returnId)
                ->firstOrFail();

            if ($materialReturn->status !== \App\Models\MaterialReturn::STATUS_PENDING) {
                DB::rollBack();

                return response()->json([
                    'status' => 'error',
                    'message' => 'Material return can only be rejected when status is pending.'
                ], 422);
            }

            $materialReturn->update([
                'status' => \App\Models\MaterialReturn::STATUS_REJECTED,
                'approval_notes' => $request->rejection_reason,
                'updated_by' => Auth::id(),
            ]);

            DB::commit();

            \Log::info("Rejected material return {$materialReturn->return_number}");

            return response()->json([
                'status' => 'success',
                'message' => 'Material return rejected successfully.',
                'data' => $materialReturn->fresh()->load(['items.product', 'warehouse', 'team'])
            ]);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            DB::rollBack();

            return response()->json([
                'status' => 'error',
                'message' => 'Material return tidak ditemukan untuk job schedule ini.'
            ], 404);
        } catch (\Exception $e) {
            DB::rollback();
            \Log::error("Failed to reject material return: " . $e->getMessage());

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to reject material return: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Find the SerialNumber tied to a returned item, by correlating the
     * MaterialReturnItem's underlying MaterialIssueItem (job_assign_schedule_id +
     * product_id + room_name) against InventoryIssuingItem - the same lookup
     * JobWebCompletionService::processPartialCompletionMaterialReturnItems() uses.
     * There is no direct FK between MaterialIssueItem and InventoryIssuingItem.
     */
    private function findSerialNumberForReturnItem(\App\Models\MaterialReturnItem $item): ?\App\Models\SerialNumber
    {
        $materialIssueItem = $item->materialIssueItem;
        if (!$materialIssueItem || !$materialIssueItem->job_assign_schedule_id) {
            return null;
        }

        $issuedItem = \App\Models\InventoryIssuingItem::where('job_assign_schedule_id', $materialIssueItem->job_assign_schedule_id)
            ->where('product_id', $materialIssueItem->product_id)
            ->whereRaw('LOWER(TRIM(room_name)) = ?', [strtolower(trim((string) $materialIssueItem->room_name))])
            ->whereNotNull('serial_number_id')
            ->whereHas('inventoryIssuing', function ($q) {
                $q->whereIn('status', ['processed', 'sent', 'received']);
            })
            ->latest('id')
            ->first();

        return $issuedItem ? \App\Models\SerialNumber::find($issuedItem->serial_number_id) : null;
    }

    /**
     * Find an Inventory Receiving that is ALREADY waiting for the goods of this
     * material return, so completing the return reuses it instead of opening a
     * second document for the same physical items.
     *
     * Two producers can queue the same returned goods:
     *  - JobWebCompletionService::processPartialCompletionMaterialReturnItems()
     *    (technician leaves the job unfinished -> auto-return, receiving keyed by
     *    the JOB number with the "(Pekerjaan tidak selesai)" note), and
     *  - queueSerialNumberReturnItem() below (receiving keyed by the RETURN number).
     *
     * Before this lookup existed, completing the auto-return created a second
     * pending receiving and re-pointed the Serial Number to it - the SN vanished
     * from the first receiving (QA: "di Inventory Receiving SBY-IRC/26-09/0004 SN
     * nya tiba-tiba hilang") and both receivings would have credited stock for the
     * same single unit once finalized.
     *
     * A receiving that is already 'received' counts too: the goods are physically
     * back and its finalize already credited the stock, so completing the return
     * afterwards must not credit (or re-queue) them a second time.
     */
    private function findReceivingForReturn(\App\Models\MaterialReturn $materialReturn): ?\App\Models\InventoryReceiving
    {
        // Read the job number without hydrating (and later serialising) the JobSchedule
        // relation - its appended accessors re-query rooms on every response.
        $jobNumber = $materialReturn->relationLoaded('jobSchedule')
            ? $materialReturn->jobSchedule?->job_number
            : JobSchedule::where('id', $materialReturn->job_schedule_id)->value('job_number');

        return \App\Models\InventoryReceiving::whereIn('status', ['pending', 'received'])
            ->where(function ($query) use ($materialReturn, $jobNumber) {
                $query->where('reference_no', $materialReturn->return_number);

                if ($jobNumber) {
                    $query->orWhere(function ($sub) use ($jobNumber) {
                        $sub->where('reference_no', $jobNumber)
                            ->where('notes', 'like', '%Job '.$jobNumber.' (Pekerjaan tidak selesai)%');
                    });
                }
            })
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
            ->latest('id')
            ->first();
    }

    /**
     * Whether $receiving already carries a line for this exact returned item.
     * Matched on the note both producers stamp with their own source id
     * ("Return item #{id} dari ..." here, "(MI Item {id})" in the partial-completion
     * path) so a receiving covering several rooms keeps one line per room instead of
     * being collapsed to one line per product.
     */
    private function findReturnReceivingItem(
        \App\Models\InventoryReceiving $receiving,
        \App\Models\MaterialReturnItem $item
    ): ?\App\Models\InventoryReceivingItem {
        return \App\Models\InventoryReceivingItem::where('inventory_receiving_id', $receiving->id)
            ->where('master_product_id', $item->product_id)
            ->where(function ($query) use ($item) {
                $query->where('notes', 'like', "%Return item #{$item->id} dari%");

                if ($item->material_issue_item_id) {
                    $query->orWhere('notes', 'like', "%(MI Item {$item->material_issue_item_id})%");
                }
            })
            ->first();
    }

    /**
     * Pass through only a receiving that can still take items (status 'pending').
     */
    private function pendingOrNull(?\App\Models\InventoryReceiving $receiving): ?\App\Models\InventoryReceiving
    {
        return $receiving && $receiving->status === 'pending' ? $receiving : null;
    }

    /**
     * Queue a Serial Number-tracked returned item into an InventoryReceiving instead
     * of crediting WarehouseProduct.quantity directly. Mirrors
     * JobWebCompletionService::processPartialCompletionMaterialReturnItems(): the SN
     * moves to status 'pending' + inventory_receiving_id now, and only becomes
     * 'ready' (stock actually credited) once a warehouse staff finalizes that
     * Inventory Receiving (InventoryReceivingController::finalize(), which validates
     * the SN was physically scanned/verified before touching stock).
     *
     * Returns the InventoryReceiving used (creating one lazily on first call), or
     * null if this item has no resolvable Serial Number (falls back to the caller
     * crediting stock directly, same as a non-serialized item).
     */
    private function queueSerialNumberReturnItem(
        \App\Models\MaterialReturn $materialReturn,
        \App\Models\MaterialReturnItem $item,
        \App\Models\Warehouse $warehouse,
        ?\App\Models\InventoryReceiving &$inventoryReceiving
    ): bool {
        $serialNumber = $this->findSerialNumberForReturnItem($item);
        if (!$serialNumber) {
            return false;
        }

        // The unit may already sit in a pending receiving queued by the partial-completion
        // auto-return. Leave it there: moving it to a second document strips the SN from
        // the first one and lets two receivings credit stock for the same unit.
        $currentReceiving = $serialNumber->inventory_receiving_id
            ? \App\Models\InventoryReceiving::where('id', $serialNumber->inventory_receiving_id)
                ->where('status', 'pending')
                ->first()
            : null;

        if ($currentReceiving) {
            $inventoryReceiving = $this->pendingOrNull($inventoryReceiving) ?: $currentReceiving;

            if (!$this->findReturnReceivingItem($currentReceiving, $item)) {
                \App\Models\InventoryReceivingItem::create([
                    'inventory_receiving_id' => $currentReceiving->id,
                    'master_product_id' => $item->product_id,
                    'notes' => "Return item #{$item->id} dari {$materialReturn->return_number}",
                    'quantity' => $item->quantity,
                    'quantity_received' => 0,
                ]);
            }

            \Log::info("Material return {$materialReturn->return_number}: SN {$serialNumber->serial_number} already queued in Receiving {$currentReceiving->receiving_number}; reusing it instead of creating a second one.");

            return true;
        }

        // Only a still-pending receiving can take this item; a finalized one already did
        // its job (the items it covers never reach here - completeMaterialReturn() skips
        // them before calling this), so fall through and open a fresh document instead.
        $targetReceiving = $this->pendingOrNull($inventoryReceiving)
            ?: $this->pendingOrNull($this->findReceivingForReturn($materialReturn));

        if ($targetReceiving) {
            $inventoryReceiving = $targetReceiving;
        } else {
            $receivingNumber = app(\App\Services\DocumentNumberService::class)
                ->generate('inventory_receiving', $warehouse->branch_id ? \App\Models\Branch::find($warehouse->branch_id)?->code : null);

            $inventoryReceiving = \App\Models\InventoryReceiving::create([
                'receiving_number' => $receivingNumber,
                'reference_no' => $materialReturn->return_number,
                'branch_id' => $warehouse->branch_id,
                'received_from' => Auth::id(),
                'received_by_old' => Auth::id(),
                'schedule_date' => now()->toDateString(),
                'status' => 'pending',
                'notes' => "Auto dari Material Return {$materialReturn->return_number} (item ber-Serial Number, menunggu verifikasi gudang).",
                'created_by' => Auth::id(),
                'updated_by' => Auth::id(),
            ]);
        }

        if (!$this->findReturnReceivingItem($inventoryReceiving, $item)) {
            \App\Models\InventoryReceivingItem::create([
                'inventory_receiving_id' => $inventoryReceiving->id,
                'master_product_id' => $item->product_id,
                'notes' => "Return item #{$item->id} dari {$materialReturn->return_number}",
                'quantity' => $item->quantity,
                'quantity_received' => 0,
            ]);
        }

        $existingNotes = trim((string) ($serialNumber->notes ?? ''));
        $returnNote = "Queued to RR {$inventoryReceiving->receiving_number} from Material Return {$materialReturn->return_number}.";

        $serialNumber->update([
            'inventory_receiving_id' => $inventoryReceiving->id,
            'warehouse_id' => $warehouse->id,
            'status' => 'pending',
            'location_type' => 'technician',
            'location_id' => Auth::id(),
            'notes' => $existingNotes === '' ? $returnNote : $existingNotes."\n".$returnNote,
            'updated_by' => Auth::id(),
        ]);

        return true;
    }

    /**
     * STUDY CASE B1: Complete material return (mark as returned)
     */
    public function completeMaterialReturn(Request $request, JobSchedule $jobSchedule, $returnId)
    {
        try {
            DB::beginTransaction();

            $materialReturn = \App\Models\MaterialReturn::whereIn('job_schedule_id', $this->getMaterialReturnJobScheduleIds($jobSchedule))
                ->where('id', $returnId)
                ->with(['items.product.productCategory', 'items.product.productType', 'items.materialIssueItem', 'warehouse'])
                ->firstOrFail();

            if ($materialReturn->status !== \App\Models\MaterialReturn::STATUS_APPROVED) {
                DB::rollBack();

                return response()->json([
                    'status' => 'error',
                    'message' => 'Material return must be approved before it can be completed.'
                ], 422);
            }

            // Mark as returned
            $materialReturn->markAsReturned(Auth::id());

            // Update warehouse stock (increase stock)
            $warehouse = $materialReturn->warehouse
                ? app(\App\Services\Warehouse\WarehousePlacementService::class)->resolveForMaterialReturn($materialReturn, $materialReturn->warehouse)
                : null;
            // An Inventory Receiving may already be waiting for these goods (auto-return
            // from a partial completion), or may already have received them back. Reuse
            // it so the return is finalised through a single document instead of a second
            // one that double-credits the stock.
            $snInventoryReceiving = $this->findReceivingForReturn($materialReturn);
            if ($warehouse) {
                foreach ($materialReturn->items as $item) {
                    $product = $item->product;
                    if (!$product) continue;

                    $qtyToReturn = $item->quantity ?? 0;
                    if ($qtyToReturn <= 0) continue;

                    // Already handled by that receiving (with or without a Serial Number):
                    // the warehouse credits the stock when it finalizes it - or already
                    // did. Crediting here too would count the same goods twice.
                    if ($snInventoryReceiving && $this->findReturnReceivingItem($snInventoryReceiving, $item)) {
                        \Log::info("Material return {$materialReturn->return_number}: item #{$item->id} ({$product->name}) already queued in Receiving {$snInventoryReceiving->receiving_number}; skipping direct stock credit.");
                        continue;
                    }

                    // Serial Number-tracked (unit) products: don't credit WarehouseProduct
                    // directly. Queue into an Inventory Receiving instead, matching the
                    // JobWebCompletionService partial-completion pattern - stock only
                    // moves once a warehouse staff finalizes that Receiving (which
                    // validates the SN was actually scanned back in). This is what fixes
                    // the "SN masih on_hand technisian" issue: completing the return alone
                    // no longer silently credits stock for units without also moving the SN.
                    if ($product->requiresSerialNumber()
                        && $this->queueSerialNumberReturnItem($materialReturn, $item, $warehouse, $snInventoryReceiving)) {
                        continue;
                    }

                    // Find or create warehouse product record
                    $warehouseProduct = \App\Models\WarehouseProduct::where('warehouse_id', $warehouse->id)
                        ->where('master_product_id', $product->id)
                        ->first();

                    if (!$warehouseProduct) {
                        $warehouseProduct = \App\Models\WarehouseProduct::create([
                            'warehouse_id' => $warehouse->id,
                            'master_product_id' => $product->id,
                            'quantity' => 0,
                            'minimum_stock' => $product->minimum_stock ?? 0,
                            'maximum_stock' => $product->maximum_stock ?? 0,
                            'created_by' => Auth::id(),
                            'updated_by' => Auth::id(),
                        ]);
                    }

                    // Update stock quantity (increase)
                    $newQuantity = $warehouseProduct->quantity + $qtyToReturn;
                    $warehouseProduct->update([
                        'quantity' => $newQuantity,
                        'updated_by' => Auth::id(),
                    ]);

                    \Log::info("Stock updated on material return: Product {$product->name}, Warehouse {$warehouse->name}, Qty: {$warehouseProduct->quantity} → {$newQuantity} (+{$qtyToReturn})");
                    
                    // Create Inventory Movement record (stock masuk kembali dari return)
                    try {
                        $documentNumberService = app(\App\Services\DocumentNumberService::class);
                        $movementNo = $documentNumberService->generate('material_return', $warehouse->branch_id ? \App\Models\Branch::find($warehouse->branch_id)?->code : null);
                        
                        $movementData = [
                            'warehouse_id' => $warehouse->id,
                            'master_product_id' => $product->id,
                            'movement_type' => 'in', // Stock masuk kembali
                            'quantity' => abs($qtyToReturn), // Positif untuk stock masuk
                            'notes' => "Material return dari teknisi. Return Number: {$materialReturn->return_number}, Product: {$product->name}, Job: {$jobSchedule->job_number}",
                            'created_by' => Auth::id(),
                            'updated_by' => Auth::id(),
                        ];
                        
                        // Add optional columns if they exist
                        $columns = \Illuminate\Support\Facades\Schema::getColumnListing('inventory_movements');
                        
                        if (in_array('movement_date', $columns)) {
                            $movementData['movement_date'] = $materialReturn->return_date ?? now()->toDateString();
                        }
                        
                        if (in_array('reference_no', $columns)) {
                            $movementData['reference_no'] = $materialReturn->return_number;
                        }
                        
                        if (in_array('reference_type', $columns)) {
                            $movementData['reference_type'] = 'material_return';
                        }
                        
                        if (in_array('reference_id', $columns)) {
                            $movementData['reference_id'] = $materialReturn->id;
                        }
                        
                        if (in_array('movement_no', $columns)) {
                            $movementData['movement_no'] = $movementNo;
                        }
                        
                        if (in_array('unit_price', $columns) && isset($item->unit_price) && $item->unit_price > 0) {
                            $movementData['unit_price'] = $item->unit_price;
                            if (in_array('total_value', $columns)) {
                                $movementData['total_value'] = $qtyToReturn * $item->unit_price;
                            }
                        }
                        
                        \App\Models\InventoryMovement::create($movementData);
                        \Log::info("✅ Inventory Movement created for material return: Movement No: {$movementNo}, Product: {$product->name}, Quantity: +{$qtyToReturn}, Warehouse: {$warehouse->name}");
                    } catch (\Exception $e) {
                        \Log::error("Failed to create Inventory Movement for material return: " . $e->getMessage());
                        // Don't throw - continue with other items
                    }
                }
            }

            // Update job schedule room material return status
            if ($materialReturn->jobScheduleRoom) {
                $materialReturn->jobScheduleRoom->update([
                    'material_return_status' => \App\Models\JobScheduleRoom::MATERIAL_RETURN_RETURNED,
                    'material_return_at' => now(),
                    'material_return_by' => Auth::id(),
                    'updated_by' => Auth::id(),
                ]);
            }

            // Material Return dari "tidak dapat menyelesaikan" dibuat tanpa job_schedule_room_id,
            // tetapi ruangan asalnya menyimpan material_return_id. Tanpa ini ruangan tetap
            // "pending" walau return sudah selesai (QA 26 Nov, JKT-IF/26-11/0004).
            if (\Illuminate\Support\Facades\Schema::hasColumn('job_schedule_rooms', 'material_return_id')) {
                \App\Models\JobScheduleRoom::where('material_return_id', $materialReturn->id)
                    ->when($materialReturn->job_schedule_room_id, fn ($query) => $query->where('id', '!=', $materialReturn->job_schedule_room_id))
                    ->where(fn ($query) => $query->whereNull('material_return_status')
                        ->orWhere('material_return_status', '!=', \App\Models\JobScheduleRoom::MATERIAL_RETURN_RETURNED))
                    ->update([
                        'material_return_status' => \App\Models\JobScheduleRoom::MATERIAL_RETURN_RETURNED,
                        'material_return_at' => now(),
                        'material_return_by' => Auth::id(),
                        'updated_by' => Auth::id(),
                    ]);
            }

            // Return cabang -> pusat: if this return was approved to forward to the
            // central warehouse, auto-create a draft InventoryTransfer (branch -> center).
            // Stock physically moves later when that transfer is shipped/received.
            $forwardedTransfer = null;
            if ($materialReturn->isForwardToCenter()) {
                $forwardedTransfer = $this->createForwardTransferForReturn($materialReturn, $warehouse);
            }

            DB::commit();

            \Log::info("✅ STUDY CASE B1: Completed material return {$materialReturn->return_number} and updated warehouse stock");

            $message = 'Material return completed successfully and warehouse stock updated.';
            if ($snInventoryReceiving && $snInventoryReceiving->fresh()?->status === 'pending') {
                $message .= " {$snInventoryReceiving->items()->count()} item menunggu di Inventory Receiving {$snInventoryReceiving->receiving_number} (stok/SN baru masuk setelah gudang verifikasi & finalize penerimaan tersebut).";
            }
            if ($forwardedTransfer) {
                $message .= " Transfer ke gudang pusat dibuat (Draft): {$forwardedTransfer->transfer_number}. Proses pengiriman & penerimaan dilakukan dari menu Inventory Transfer.";
            }

            return response()->json([
                'status' => 'success',
                'message' => $message,
                'data' => $materialReturn->load(['items.product', 'warehouse', 'team', 'returnedBy', 'inventoryTransfer'])
            ]);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            DB::rollBack();

            return response()->json([
                'status' => 'error',
                'message' => 'Material return tidak ditemukan untuk job schedule ini.'
            ], 404);
        } catch (\Exception $e) {
            DB::rollback();
            \Log::error("❌ STUDY CASE B1: Failed to complete material return: " . $e->getMessage());
            
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to complete material return: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * STUDY CASE B1: Get material returns for a job schedule
     */
    public function getMaterialReturns(JobSchedule $jobSchedule)
    {
        $materialReturns = \App\Models\MaterialReturn::whereIn('job_schedule_id', $this->getMaterialReturnJobScheduleIds($jobSchedule))
            ->with([
                'items.product',
                'warehouse',
                'team',
                'jobScheduleRoom',
                'approvedBy',
                'returnedBy',
                'createdBy',
                'inventoryTransfer:id,transfer_number,status,to_warehouse_id',
                'inventoryTransfer.toWarehouse:id,name'
            ])
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $materialReturns
        ]);
    }

    private function getMaterialReturnJobScheduleIds(JobSchedule $jobSchedule): array
    {
        if (!$jobSchedule->job_advice_id) {
            return [$jobSchedule->id];
        }

        $siblingJobIds = \App\Models\JobSchedule::where('job_advice_id', $jobSchedule->job_advice_id)
            ->where('building_id', $jobSchedule->building_id)
            ->where('type', $jobSchedule->type)
            ->pluck('id')
            ->toArray();

        return $siblingJobIds ?: [$jobSchedule->id];
    }

    /**
     * STUDY CASE B1: Get material issue items for a room (for material return form)
     */
    public function getMaterialIssueItemsForRoom(JobSchedule $jobSchedule, $roomId)
    {
        try {
            // MOM: Determine sibling job IDs (same JA + Building + Type)
            $siblingJobIds = [$jobSchedule->id];
            if ($jobSchedule->job_advice_id) {
                $siblingJobIds = \App\Models\JobSchedule::where('job_advice_id', $jobSchedule->job_advice_id)
                    ->where('building_id', $jobSchedule->building_id)
                    ->where('type', $jobSchedule->type)
                    ->pluck('id')
                    ->toArray();
            }

            // Find job schedule room in current job OR siblings
            $jobScheduleRoom = \App\Models\JobScheduleRoom::whereIn('job_schedule_id', $siblingJobIds)
                ->where('id', $roomId)
                ->firstOrFail();

            $roomName = trim(strtolower($jobScheduleRoom->room_name));

            // MOM: Determine sibling job IDs (same JA + Building + Type) for Job View context
            $siblingJobIds = [$jobSchedule->id];
            if ($jobSchedule->job_advice_id) {
                $siblingJobIds = \App\Models\JobSchedule::where('job_advice_id', $jobSchedule->job_advice_id)
                    ->where('building_id', $jobSchedule->building_id)
                    ->where('type', $jobSchedule->type)
                    ->pluck('id')
                    ->toArray();
            }

            // Get material issues related to this job or its siblings
            $materialIssues = \App\Models\MaterialIssue::whereHas('jobAssignMaterialIssues.jobAssignSchedule', function($q) use ($siblingJobIds) {
                $q->whereIn('job_schedule_id', $siblingJobIds);
            })
            ->with(['items.product', 'warehouse'])
            ->get();

            // Filter items by room name (case-insensitive & trim)
            $items = [];
            foreach ($materialIssues as $materialIssue) {
                foreach ($materialIssue->items as $item) {
                    $itemRoomName = trim(strtolower($item->room_name));
                    if ($itemRoomName === $roomName) {
                        $items[] = [
                            'id' => $item->id,
                            'material_issue_id' => $materialIssue->id,
                            'material_issue_number' => $materialIssue->issue_number,
                            'product_id' => $item->product_id,
                            'product_name' => $item->product->name ?? 'Unknown Product',
                            'quantity' => $item->quantity,
                            'convert' => $item->convert ?? 1,
                            'bom_quantity' => $item->bom_quantity ?? 0,
                            'room_name' => $item->room_name,
                            'warehouse_id' => $materialIssue->warehouse_id,
                            'warehouse_name' => $materialIssue->warehouse->name ?? 'Unknown Warehouse',
                        ];
                    }
                }
            }

            return response()->json([
                'status' => 'success',
                'data' => $items
            ]);

        } catch (\Exception $e) {
            \Log::error("❌ STUDY CASE B1: Failed to get material issue items for room: " . $e->getMessage());
            
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to get material issue items: ' . $e->getMessage(),
                'data' => []
            ], 500);
        }
    }

    /**
     * Create material return issue (legacy method - kept for backward compatibility)
     */
    private function createMaterialReturnIssue($jobSchedule)
    {
        // This would integrate with MaterialIssue model
        // For now, we'll just log it
        \Log::info('Material return issue created for job schedule: ' . $jobSchedule->id);
    }

    /**
     * Send force majeure notifications
     */
    private function sendForceMajeureNotifications($jobSchedule)
    {
        try {
            // Get all admin users
            $admins = User::whereHas('roles', function($q) {
                $q->where('name', 'like', '%admin%')
                  ->orWhere('name', 'like', '%supervisor%')
                  ->orWhere('name', 'like', '%manager%');
            })->where('is_active', true)->get();

            foreach ($admins as $admin) {
                \App\Models\Notification::create([
                    'user_id' => $admin->id,
                    'title' => 'Force Majeure Reported',
                    'message' => "Force majeure reported for Job Schedule #{$jobSchedule->job_number} - {$jobSchedule->force_majeure_status}",
                    'platform' => 'web',
                    'type' => 'warning',
                    'action_url' => "/operational/job-schedules/{$jobSchedule->id}",
                    'is_read' => false,
                    'created_by' => Auth::id(),
                    'pada' => now()
                ]);
            }

            \Log::info('Force majeure notifications sent for job schedule: ' . $jobSchedule->id);
        } catch (\Exception $e) {
            \Log::error('Error sending force majeure notifications: ' . $e->getMessage());
        }
    }

    /**
     * Send reassignment notifications
     */
    private function sendReassignmentNotifications($jobSchedule)
    {
        // This would integrate with notification system
        \Log::info('Reassignment notification sent for job schedule: ' . $jobSchedule->id);
    }

    /**
     * Send reschedule notifications
     */
    private function sendRescheduleNotifications($jobSchedule)
    {
        // This would integrate with notification system
        \Log::info('Reschedule notification sent for job schedule: ' . $jobSchedule->id);
    }


    // ========================================
    // TEAM ASSIGNMENT MANAGEMENT
    // ========================================

    /**
     * Get job assignments (API endpoint)
     */
    public function getAssignments(JobSchedule $jobSchedule)
    {
        $assignments = JobAssignment::where('job_number', $jobSchedule->job_number)
            ->with(['team', 'assignedBy', 'createdBy'])
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $assignments
        ]);
    }

    /**
     * Accept job assignment (for team members)
     */
    public function acceptAssignment(Request $request, JobAssignment $assignment)
    {
        try {
            $assignment->accept(Auth::id());

            return response()->json([
                'status' => 'success',
                'message' => 'Job assignment accepted successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Error accepting assignment: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Start job assignment
     */
    public function startAssignment(Request $request, JobAssignment $assignment)
    {
        try {
            $assignment->start(Auth::id());

            return response()->json([
                'status' => 'success',
                'message' => 'Job started successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Error starting job: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Complete job assignment
     */
    public function completeAssignment(Request $request, JobAssignment $assignment)
    {
        $validator = Validator::make($request->all(), [
            'completion_notes' => 'nullable|string|max:500'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            $assignment->complete($request->completion_notes, Auth::id());

            return response()->json([
                'status' => 'success',
                'message' => 'Job completed successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Error completing job: ' . $e->getMessage()
            ], 500);
        }
    }

    // ========================================
    // MATERIAL MANAGEMENT
    // ========================================

    /**
     * Get job materials
     */
    public function getMaterials(JobSchedule $jobSchedule)
    {
        $materials = $jobSchedule->jobMaterials()
            ->with(['masterProduct', 'issuedBy', 'receivedBy'])
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $materials
        ]);
    }

    /**
     * Add material requirement
     */
    public function addMaterial(Request $request, JobSchedule $jobSchedule)
    {
        $validator = Validator::make($request->all(), [
            'master_product_id' => 'required|exists:master_products,id',
            'required_quantity' => 'required|integer|min:1',
            'notes' => 'nullable|string|max:500'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            $material = JobMaterial::create([
                'job_schedule_id' => $jobSchedule->id,
                'master_product_id' => $request->master_product_id,
                'required_quantity' => $request->required_quantity,
                'notes' => $request->notes,
                'created_by' => Auth::id()
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Material requirement added successfully',
                'data' => $material->load(['masterProduct', 'createdBy'])
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Error adding material requirement: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Issue material
     */
    public function issueMaterial(Request $request, JobMaterial $material)
    {
        $validator = Validator::make($request->all(), [
            'issued_quantity' => 'required|integer|min:1|max:' . $material->required_quantity,
            'received_by' => 'required|exists:users,id'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            $material->update([
                'issued_quantity' => $request->issued_quantity,
                'status' => 'issued',
                'issued_by' => Auth::id(),
                'received_by' => $request->received_by,
                'issued_at' => now(),
                'received_at' => now(),
                'updated_by' => Auth::id()
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Material issued successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Error issuing material: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Return material
     */
    public function returnMaterial(Request $request, JobMaterial $material)
    {
        $validator = Validator::make($request->all(), [
            'returned_quantity' => 'required|integer|min:0|max:' . $material->issued_quantity,
            'notes' => 'nullable|string|max:500'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            $material->update([
                'returned_quantity' => $request->returned_quantity,
                'status' => 'returned',
                'returned_at' => now(),
                'notes' => $request->notes,
                'updated_by' => Auth::id()
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Material returned successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Error returning material: ' . $e->getMessage()
            ], 500);
        }
    }

    // ========================================
    // PERIODIC JOB MANAGEMENT
    // ========================================

    /**
     * Create periodic job
     */
    public function createPeriodicJob(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'contract_id' => 'required|exists:contracts,id',
            'building_id' => 'required|exists:buildings,id',
            'master_rental_id' => 'required|exists:master_rentals,id',
            'job_type' => 'required|in:install,service,remove',
            'service_frequency_months' => 'required|integer|min:1',
            'start_date' => 'required|date',
            'end_date' => 'nullable|date|after:start_date',
            'auto_generate' => 'boolean',
            'notes' => 'nullable|string|max:500'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            $periodicJob = PeriodicJob::create([
                'contract_id' => $request->contract_id,
                'building_id' => $request->building_id,
                'master_rental_id' => $request->master_rental_id,
                'job_type' => $request->job_type,
                'service_frequency_months' => $request->service_frequency_months,
                'start_date' => $request->start_date,
                'end_date' => $request->end_date,
                'next_job_date' => $request->start_date,
                'auto_generate' => $request->auto_generate ?? true,
                'notes' => $request->notes,
                'created_by' => Auth::id()
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Periodic job created successfully',
                'data' => $periodicJob->load(['contract', 'building', 'masterRental'])
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Error creating periodic job: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Generate periodic jobs
     */
    public function generatePeriodicJobs()
    {
        try {
            $periodicJobs = PeriodicJob::dueForGeneration()->get();
            $generatedJobs = [];

            foreach ($periodicJobs as $periodicJob) {
                if ($periodicJob->canGenerateJob()) {
                    $jobSchedule = $periodicJob->generateNextJob();
                    if ($jobSchedule) {
                        $generatedJobs[] = $jobSchedule;
                    }
                }
            }

            return response()->json([
                'status' => 'success',
                'message' => 'Periodic jobs generated successfully',
                'data' => [
                    'generated_count' => count($generatedJobs),
                    'generated_jobs' => $generatedJobs
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Error generating periodic jobs: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get periodic jobs
     */
    public function getPeriodicJobs(Request $request)
    {
        $query = PeriodicJob::with(['contract', 'building', 'masterRental', 'createdBy']);

        if ($request->filled('contract_id')) {
            $query->where('contract_id', $request->contract_id);
        }

        if ($request->filled('building_id')) {
            $query->where('building_id', $request->building_id);
        }

        if ($request->filled('job_type')) {
            $query->where('job_type', $request->job_type);
        }

        if ($request->filled('is_active')) {
            $query->where('is_active', $request->is_active);
        }

        $periodicJobs = $query->orderBy('next_job_date', 'asc')->paginateStd(25);

        return response()->json([
            'status' => 'success',
            'data' => $periodicJobs
        ]);
    }

    /**
     * Trigger auto invoice generation when job is completed (Berdasarkan BRD)
     */
    private function triggerAutoInvoiceGeneration($contractId)
    {
        try {
            $invoiceService = app(\App\Services\Finance\InvoiceGenerationService::class);
            $invoiceService->attemptAutoInvoiceForContract($contractId);
            \Log::info("Auto invoice check executed for contract {$contractId} using period-based invoice generation");

        } catch (\Exception $e) {
            \Log::error("Failed to trigger auto invoice generation for contract {$contractId}: " . $e->getMessage());
            // Don't throw exception to avoid breaking the main workflow
        }
    }

    public function bulkDelete(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ids' => 'required|array',
            'ids.*' => 'exists:job_schedules,id'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid data provided',
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            $count = JobSchedule::whereIn('id', $request->ids)->delete();
            
            return response()->json([
                'success' => true,
                'message' => "{$count} data berhasil dihapus.",
                'count' => $count
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Data gagal dihapus: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Bulk Suspend or DPF job schedules
     */
    public function bulkSuspendDpf(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ids' => 'required|array',
            'ids.*' => 'exists:job_schedules,id',
            'action' => 'required|in:suspend,dpf'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'status' => 'error',
                'message' => 'Invalid data provided',
                'errors' => $validator->errors()
            ], 422);
        }

        $requiredPermission = $request->action === 'suspend'
            ? 'operational.job-schedules-suspend.update'
            : 'operational.job-schedules-dpf.update';

        if (!Auth::user()?->hasPermission($requiredPermission)) {
            return response()->json([
                'success' => false,
                'status' => 'error',
                'message' => 'Unauthorized. You do not have the required permission to access this resource.',
                'error' => 'permission_denied'
            ], 403);
        }

        try {
            DB::beginTransaction();
            
            $jobSchedules = JobSchedule::with('jobAdvice')->whereIn('id', $request->ids)->get();
            $count = 0;
            $errors = [];
            
            foreach ($jobSchedules as $jobSchedule) {
                try {
                    // MOM: Only service_routine type can be suspended/dpf
                    // Other types (install, install_free, service_first) cannot be suspended/dpf
                    if (!$jobSchedule->canBeSuspendedOrDpf()) {
                        $errors[] = "Job {$jobSchedule->job_number}: Suspend/DPF tidak dapat diberlakukan pada job type '{$jobSchedule->display_type}'. Hanya service routine yang bisa di-suspend/dpf.";
                        continue;
                    }
                    
                    if ($request->action === 'suspend') {
                        $jobSchedule->suspend();
                        // Add note if provided
                        if ($request->has('notes')) {
                            $jobSchedule->update([
                                'internal_notes' => ($jobSchedule->internal_notes ?? '') . "\n[SUSPEND] " . $request->notes,
                                'updated_by' => Auth::id()
                            ]);
                        } else {
                            $jobSchedule->update([
                                'internal_notes' => ($jobSchedule->internal_notes ?? '') . "\n[SUSPEND] Applied via bulk action",
                                'updated_by' => Auth::id()
                            ]);
                        }
                    } else { // dpf
                        // Get old status before changing
                        $oldStatus = $jobSchedule->status;
                        
                        $jobSchedule->markAsDpf();
                        
                        // Reload job schedule with relationships
                        $jobSchedule->refresh();
                        $jobSchedule->load('jobAdvice');
                        
                        // Add note if provided
                        if ($request->has('notes')) {
                            $jobSchedule->update([
                                'internal_notes' => ($jobSchedule->internal_notes ?? '') . "\n[DPF] " . $request->notes,
                                'updated_by' => Auth::id()
                            ]);
                        } else {
                            $jobSchedule->update([
                                'internal_notes' => ($jobSchedule->internal_notes ?? '') . "\n[DPF] Applied via bulk action",
                                'updated_by' => Auth::id()
                            ]);
                        }
                        
                        // Trigger invoice generation for DPF (if applicable)
                        $jobAdvice = $jobSchedule->jobAdvice;
                        
                        if ($jobAdvice) {
                            // Check if this is Install Free (from Quotation, no contract_id)
                            $isInstallFree = ($jobAdvice->type === 'install_free' || strtolower($jobAdvice->type ?? '') === 'install free');
                            
                            if ($isInstallFree) {
                                // Install Free: Skip invoice generation (expected behavior)
                                \Log::info("DPF Bulk Action - Job: {$jobSchedule->job_number} (Install Free from Quotation) - Skipping invoice generation as per requirement (Install Free = no invoice, even for DPF)");
                            } elseif ($jobAdvice->contract_id) {
                                // Has contract_id: Check if install free/trial
                                $isInstallFreeOrTrial = $this->isInstallFreeOrTrial($jobSchedule, $jobAdvice);
                                
                                if (!$isInstallFreeOrTrial) {
                                    \Log::info("DPF Bulk Action - Job: {$jobSchedule->job_number} - Triggering invoice generation for contract {$jobAdvice->contract_id}");
                                    $this->triggerAutoInvoiceGeneration($jobAdvice->contract_id);
                                } else {
                                    \Log::info("DPF Bulk Action - Job: {$jobSchedule->job_number} - Skipping invoice generation (install free/trial)");
                                }
                            } else {
                                // No contract_id and not install free: This might be an issue
                                \Log::warning("DPF Bulk Action - Job: {$jobSchedule->job_number}, JobAdvice: {$jobAdvice->job_advice_number} - No contract_id found and not identified as Install Free. Invoice cannot be generated.");
                            }
                        } else {
                            \Log::warning("DPF Bulk Action - Job: {$jobSchedule->job_number} - No JobAdvice found. Invoice cannot be generated.");
                        }
                    }
                    
                    $count++;
                } catch (\Exception $e) {
                    $errors[] = "Job {$jobSchedule->job_number}: " . $e->getMessage();
                    \Log::error("Failed to apply {$request->action} to job {$jobSchedule->job_number}: " . $e->getMessage());
                }
            }
            
            DB::commit();
            
            $actionText = $request->action === 'suspend' ? 'suspended' : 'marked as DPF';
            
            if ($count === count($request->ids)) {
                return response()->json([
                    'success' => true,
                    'status' => 'success',
                    'message' => "Successfully {$actionText} {$count} job schedule(s)",
                    'count' => $count
                ]);
            } else {
                return response()->json([
                    'success' => true,
                    'status' => 'partial',
                    'message' => "Partially successful: {$actionText} {$count} of " . count($request->ids) . " job schedule(s)",
                    'count' => $count,
                    'errors' => $errors
                ]);
            }
        } catch (\Exception $e) {
            DB::rollback();
            return response()->json([
                'success' => false,
                'status' => 'error',
                'message' => 'Error applying action: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Show team assignments page
     */
    public function showAssignments(JobSchedule $jobSchedule)
    {
        // Load job schedule with relationships
        $jobSchedule->load([
            'jobAdvice.customer',
            'building',
            'room',
            'createdBy'
        ]);
        
        return view('operational.job-schedules.assignments', compact('jobSchedule'));
    }

    /**
     * Show materials page
     */
    public function showMaterials(JobSchedule $jobSchedule)
    {
        // Load job schedule with relationships
        // MOM9: Also load quotation for install_free material filtering
        $jobSchedule->load([
            'jobAdvice.customer',
            'jobAdvice.quotation', // For quotation_id access in install_free
            'building',
            'room',
            'createdBy'
        ]);
        
        return view('operational.job-schedules.materials', compact('jobSchedule'));
    }

    /**
     * MOM6: Auto-create remove job after install completed
     * 
     * "ketika di aplikasi teknisi, teknisi sudah selesai job install unitnya, dan sudah oke finish di aplikasi,
     *  maka system akan otomatis create data jadwal untuk remove unitnya, tanggalnya sesuai dengan data di JA."
     */
    private function autoCreateRemoveJob(JobSchedule $installJob, $jobAdvice)
    {
        try {
            // Determine if this is install free or regular install
            $jaTypeLower = strtolower(trim($jobAdvice->type ?? ''));
            $isInstallFree = in_array($jaTypeLower, ['install_free', 'install free']);
            
            // Set correct remove type based on install type
            $removeType = $isInstallFree ? 'remove_free' : 'remove';
            
            $jobAdvice->load('rooms');

            $completedRooms = \App\Models\JobScheduleRoom::where('job_schedule_id', $installJob->id)
                ->where('status', \App\Models\JobScheduleRoom::STATUS_COMPLETED)
                ->whereNotNull('job_advice_room_id')
                ->get()
                ->unique(function ($room) {
                    if ($room->job_advice_room_id) {
                        return 'ja-room:' . $room->job_advice_room_id;
                    }

                    if ($room->room_id) {
                        return 'room:' . $room->room_id;
                    }

                    return 'name:' . strtolower(trim((string) $room->room_name));
                })
                ->values();

            if ($completedRooms->isEmpty()) {
                \Log::warning("Skipping remove job creation for install job {$installJob->job_number}: no completed rooms found.");
                return;
            }

            $completedJobAdviceRoomIds = $completedRooms->pluck('job_advice_room_id')->unique()->values();
            $completedPhysicalRoomKeys = $completedRooms->map(function ($room) {
                if ($room->room_id) {
                    return 'room:' . $room->room_id;
                }

                return 'name:' . strtolower(trim((string) $room->room_name));
            })->filter()->values();

            $roomsNeedingRemove = $jobAdvice->rooms
                ->whereIn('id', $completedJobAdviceRoomIds)
                ->unique(function ($room) {
                    if ($room->id) {
                        return 'ja-room:' . $room->id;
                    }

                    $roomId = $room->room_id
                        ?? $room->contractRoom?->room_id
                        ?? $room->quotationRoom?->room_id;

                    if ($roomId) {
                        return 'room:' . $roomId;
                    }

                    return 'name:' . strtolower(trim((string) $room->room_name));
                })
                ->filter(function ($room) use ($completedPhysicalRoomKeys) {
                    $roomId = $room->room_id
                        ?? $room->contractRoom?->room_id
                        ?? $room->quotationRoom?->room_id;
                    $key = $roomId
                        ? 'room:' . $roomId
                        : 'name:' . strtolower(trim((string) $room->room_name));

                    return $completedPhysicalRoomKeys->contains($key)
                        && !$this->activeRemoveRoomExistsForJobAdviceRoom((int) $room->id);
                })
                ->values();

            // QA 26 Nov 2026: ruangan trial yang sudah masuk kontrak tidak dicabut (unit tetap
            // di lokasi); hanya ruangan di luar kontrak yang dibuatkan Remove Free.
            if ($isInstallFree) {
                $quotationNumber = $jobAdvice->quotation?->quotation_number ?? $installJob->quotation_number;
                $contractedRoomIds = app(\App\Services\Operational\InstallFreeContractRoomScope::class)
                    ->contractedRoomIdsForQuotationNumber($quotationNumber);
                if ($contractedRoomIds->isNotEmpty()) {
                    $roomsNeedingRemove = $roomsNeedingRemove
                        ->reject(function ($room) use ($contractedRoomIds) {
                            $roomId = app(\App\Services\Operational\InstallFreeContractRoomScope::class)->jobAdviceRoomPhysicalId($room);

                            return ! $roomId || $contractedRoomIds->contains($roomId);
                        })
                        ->values();
                }
            }

            if ($roomsNeedingRemove->isEmpty()) {
                \Log::info("Remove job already linked for all completed rooms in Job Advice {$jobAdvice->job_advice_number}. Skipping.");
                return;
            }
            
            // Generate job number using DocumentNumberService with RV/RF remove codes
            $documentNumberService = app(\App\Services\DocumentNumberService::class);
            $jobNumber = $documentNumberService->generate(
                $isInstallFree ? 'remove_free' : 'remove',
                null, // Branch code will be determined from building
                $installJob->building_id,
                null,
                null,
                null,
                null,
                null,
                $jobAdvice->remove_date
            );
            
            // MOM13: Build room list for internal_notes
            $roomNames = $roomsNeedingRemove->pluck('room_name')->filter()->toArray();
            $roomListNote = count($roomNames) > 0 
                ? "\n[Rooms: " . implode(', ', $roomNames) . "]"
                : '';
            
            // Create remove job with same details as install job
            $removeJob = JobSchedule::create([
                'job_number' => $jobNumber,
                'type' => $removeType, // Dynamic: remove or remove_free
                'status' => 'new_job',
                'job_advice_id' => $jobAdvice->id,
                'building_id' => $installJob->building_id,
                'building_name' => $installJob->building_name,
                'company_name' => $installJob->company_name,
                'contract_number' => $installJob->contract_number,
                'quotation_number' => $installJob->quotation_number,
                'room_id' => null, // MOM13: All rooms via job_advice_id
                'schedule_date' => $jobAdvice->remove_date, // Use remove date from Job Advice
                'expected_date' => $jobAdvice->remove_date,
                'internal_notes' => "Auto-created {$removeType} job after install {$installJob->job_number} completed. JA: {$jobAdvice->job_advice_number}{$roomListNote}",
                'material_checked' => true, // Remove job: no material verification needed (units from Unit On Wall)
                'material_checked_at' => now(), // Auto-set material checked
                'created_by' => \App\Models\User::first()?->id ?? null, // Use first user or null
                'updated_by' => \App\Models\User::first()?->id ?? null
            ]);
            
            // MOM13: Link remove job to all JA Rooms
            foreach ($roomsNeedingRemove as $jaRoom) {
                $jaRoom->update(['remove_job_schedule_id' => $removeJob->id]);

                \App\Models\JobScheduleRoom::firstOrCreate(
                    [
                        'job_schedule_id' => $removeJob->id,
                        'job_advice_room_id' => $jaRoom->id,
                    ],
                    [
                        'room_name' => $jaRoom->room_name,
                        'room_id' => $jaRoom->room_id
                            ?? $jaRoom->contractRoom?->room_id
                            ?? $jaRoom->quotationRoom?->room_id,
                        'status' => \App\Models\JobScheduleRoom::STATUS_PENDING,
                        'created_by' => \App\Models\User::first()?->id ?? null,
                        'updated_by' => \App\Models\User::first()?->id ?? null,
                    ]
                );
            }
            
            \Log::info("Auto-created remove job {$removeJob->job_number} for JA {$jobAdvice->job_advice_number} with material_checked = true (units from Unit On Wall)");
            
            return $removeJob;
            
        } catch (\Exception $e) {
            \Log::error("Failed to auto-create remove job for JA {$jobAdvice->job_advice_number}: " . $e->getMessage());
            // Don't throw - non-critical error
        }
    }

    private function activeRemoveRoomExistsForJobAdviceRoom(int $jobAdviceRoomId): bool
    {
        return \App\Models\JobScheduleRoom::where('job_advice_room_id', $jobAdviceRoomId)
            ->whereHas('jobSchedule', function ($query) {
                $query->whereIn('type', ['remove', 'remove_free', 'remove free'])
                    ->whereNotIn('status', ['cancelled', 'undone']);
            })
            ->exists();
    }

    private function activeRemoveRoomExistsForPhysicalRoom($roomId, ?string $roomName = null): bool
    {
        $normalizedRoomName = strtolower(trim((string) $roomName));
        if (!$roomId && $normalizedRoomName === '') {
            return false;
        }

        return \App\Models\JobScheduleRoom::where(function ($query) use ($roomId, $normalizedRoomName) {
                if ($roomId) {
                    $query->where('room_id', $roomId);
                }

                if ($normalizedRoomName !== '') {
                    $method = $roomId ? 'orWhereRaw' : 'whereRaw';
                    $query->{$method}('LOWER(TRIM(room_name)) = ?', [$normalizedRoomName]);
                }
            })
            ->whereHas('jobSchedule', function ($query) {
                $query->whereIn('type', ['remove', 'remove_free', 'remove free'])
                    ->whereNotIn('status', ['cancelled', 'undone']);
            })
            ->exists();
    }

    /**
     * Check if all service periods are completed and create remove job if needed
     * Only for install type (not install free)
     * 
     * "untuk install, remove job baru dibuat setelah semua service period selesai"
     * Contoh: jika service period 12x, maka remove job baru dibuat setelah service ke-12 selesai
     */
    private function checkAndCreateRemoveJobAfterAllServicesComplete(JobSchedule $completedServiceJob, $jobAdvice)
    {
        try {
            // Skip if no job advice or remove_date
            if (!$jobAdvice || !$jobAdvice->remove_date) {
                return;
            }
            
            // Cek apakah ada install job yang completed untuk job advice ini
            $installJob = JobSchedule::where('job_advice_id', $jobAdvice->id)
                ->whereIn('type', ['install', 'Install'])
                ->whereIn('status', ['completed', 'done_job'])
                ->first();
            
            if (!$installJob) {
                \Log::info("No completed install job found for Job Advice {$jobAdvice->job_advice_number}. Skipping remove job check.");
                return;
            }
            
            // Cek apakah ini Install Free atau Install biasa
            $isInstallFree = false;
            $installFreeJob = JobSchedule::where('job_advice_id', $jobAdvice->id)
                ->whereIn('type', ['Install Free', 'install_free'])
                ->whereIn('status', ['completed', 'done_job'])
                ->first();
            
            if ($installFreeJob) {
                $isInstallFree = true;
            }
            
            // Jika Install Free, skip (remove job sudah dibuat saat install selesai)
            if ($isInstallFree) {
                \Log::info("This is Install Free. Remove job should already be created. Skipping.");
                return;
            }
            
            // Cek apakah remove job sudah ada
            $existingRemoveJob = JobSchedule::where('job_advice_id', $jobAdvice->id)
                ->where('type', 'remove')
                ->first();
            
            if ($existingRemoveJob) {
                \Log::info("Remove job already exists for Job Advice {$jobAdvice->job_advice_number}. Skipping.");
                return;
            }
            
            // Hitung total service yang seharusnya ada berdasarkan contract
            $totalExpectedServices = $this->getTotalExpectedServices($jobAdvice);
            
            if ($totalExpectedServices === null) {
                \Log::warning("Cannot determine total expected services for Job Advice {$jobAdvice->job_advice_number}. Skipping remove job creation.");
                return;
            }
            
            // Hitung service yang sudah completed (termasuk change_rental)
            $serviceTypes = ['service', 'servis', 'change_rental', 'change rental'];
            $completedServicesCount = JobSchedule::where('job_advice_id', $jobAdvice->id)
                ->whereIn('type', $serviceTypes)
                ->whereIn('status', ['completed', 'done_job'])
                ->count();
            
            \Log::info("Checking remove job creation for Job Advice {$jobAdvice->job_advice_number}: Completed services/replacement = {$completedServicesCount}, Total expected = {$totalExpectedServices}");
            
            // Jika semua service sudah completed, create remove job
            if ($completedServicesCount >= $totalExpectedServices) {
                \Log::info("All service/replacement periods ({$completedServicesCount}/{$totalExpectedServices}) are completed. Creating remove job...");
                $this->autoCreateRemoveJob($installJob, $jobAdvice);
            } else {
                \Log::info("Not all service periods completed yet ({$completedServicesCount}/{$totalExpectedServices}). Remove job will be created later.");
            }
            
        } catch (\Exception $e) {
            \Log::error("Failed to check and create remove job after all services complete for JA {$jobAdvice->job_advice_number}: " . $e->getMessage());
            // Don't throw - non-critical error
        }
    }

    /**
     * Get total expected services for a job advice based on rental frequency and contract period
     */
    private function getTotalExpectedServices($jobAdvice)
    {
        try {
            // Load rooms with rental product
            $jobAdvice->load(['rooms.rentalProduct.serviceFrequency', 'contract']);
            
            if (!$jobAdvice->rooms || $jobAdvice->rooms->isEmpty()) {
                return null;
            }
            
            // Ambil dari room pertama (asumsi semua room punya service frequency yang sama)
            $firstRoom = $jobAdvice->rooms->first();
            $rental = $firstRoom->rentalProduct;
            
            if (!$rental || !$rental->serviceFrequency) {
                return null;
            }
            
            $serviceFrequency = $rental->serviceFrequency;
            $frequencyTimesPerMonth = $serviceFrequency->frequency_times_per_month ?? 1;
            
            // Get contract period
            $contract = $jobAdvice->contract;
            if (!$contract || !$contract->start_date || !$contract->end_date) {
                return null;
            }
            
            $startDate = \Carbon\Carbon::parse($contract->start_date);
            $endDate = \Carbon\Carbon::parse($contract->end_date);
            $rentalPeriodMonths = $startDate->diffInMonths($endDate) + 1; // +1 to include both start and end month
            
            // Total service = frequency_times_per_month × rental_period_months
            $totalServices = $frequencyTimesPerMonth * $rentalPeriodMonths;
            
            return $totalServices;
            
        } catch (\Exception $e) {
            \Log::error("Failed to get total expected services for Job Advice {$jobAdvice->job_advice_number}: " . $e->getMessage());
            return null;
        }
    }

    /**
     * UAT 24 Nov 2026: menu Serial Number & Unit On Wall baru terisi setelah SELURUH job
     * selesai (BA date). Room yang sudah complete kini langsung tercatat: dipanggil setiap
     * kali satu room selesai (APK maupun web). autoCreateUnitOnWall() hanya memproses room
     * berstatus completed dan melewati SN yang sudah ada di room itu, jadi aman diulang - saat
     * job selesai nanti, pemanggilan yang lama tidak membuat unit dobel.
     *
     * Hanya job pemasangan (Install/IR, Install Free/IF, Ganti Rental); service tidak
     * memasang unit baru.
     */
    /**
     * Apakah job Install Free ini perlu dibuatkan Remove Free sekarang.
     *
     * Dulu syaratnya "Unit On Wall baru saja dibuat oleh autoCreateUnitOnWall() di panggilan
     * yang sama". Sejak 25 Nov (createUnitOnWallForCompletedRooms) unit sudah tercatat saat
     * ruangan selesai, jadi saat BA panggilan itu mengembalikan false dan Remove Free tidak
     * pernah dibuat (QA 26 Nov, JKT-JA/26-11/0003 Ruang-1 & Ruang-6). Syarat yang benar tetap
     * sama maknanya — "unit memang terpasang" (MOM8) — tapi dibaca dari data: ada Unit On Wall
     * aktif hasil job install ini. generateRemoveFreeSchedule() sendiri sudah idempoten per
     * ruangan, jadi memanggilnya lagi tidak membuat Remove Free dobel.
     *
     * Trial yang SQ-nya sudah menjadi kontrak tidak dibuatkan Remove Free (unit tetap di lokasi;
     * ContractWizardController juga membatalkan Remove Free saat kontrak dibuat), supaya unpost
     * lalu BA ulang tidak memunculkannya kembali.
     */
    public function installFreeNeedsRemoveFree(JobSchedule $installJob, $jobAdvice, bool $unitCreatedNow = false): bool
    {
        if (! $jobAdvice || ! $jobAdvice->remove_date) {
            return false;
        }

        $hasUnitOnWall = $unitCreatedNow || UnitOnWall::where('install_job_schedule_id', $installJob->id)
            ->where('status', 'active')
            ->exists();

        if (! $hasUnitOnWall) {
            return false;
        }

        $quotationNumber = $jobAdvice->quotation?->quotation_number ?? $installJob->quotation_number;
        if ($quotationNumber && Contract::whereHas('quotation', fn ($query) => $query->where('quotation_number', $quotationNumber))->exists()) {
            // QA 26 Nov 2026 (Ruang-3 tidak ikut SQ-2): yang tetap di lokasi hanya ruangan yang
            // masuk kontrak. Ruangan trial lain tetap butuh Remove Free.
            return $this->installFreeRoomsOutsideContract($installJob, $quotationNumber)->isNotEmpty();
        }

        return true;
    }

    /**
     * Ruangan selesai di job Install Free yang TIDAK masuk kontrak dari SQ yang sama.
     * Ruangan yang tak terbaca room_id-nya dianggap sudah dikontrak (perilaku lama: tanpa Remove Free).
     */
    private function installFreeRoomsOutsideContract(JobSchedule $installJob, string $quotationNumber): \Illuminate\Support\Collection
    {
        $scope = app(\App\Services\Operational\InstallFreeContractRoomScope::class);
        $contracted = $scope->contractedRoomIdsForQuotationNumber($quotationNumber);

        return \App\Models\JobScheduleRoom::with('jobAdviceRoom.contractRoom', 'jobAdviceRoom.quotationRoom')
            ->where('job_schedule_id', $installJob->id)
            ->where('status', \App\Models\JobScheduleRoom::STATUS_COMPLETED)
            ->get()
            ->map(fn ($room) => $scope->physicalRoomId($room))
            ->filter(fn ($roomId) => $roomId && ! $contracted->contains($roomId))
            ->unique()
            ->values();
    }

    /**
     * Jumlah Unit On Wall yang boleh dibuat untuk satu JA room = qty (operational) x jumlah unit di
     * BOM rental (aturan sama dengan APK requiredUnitSlotCountForRoom). Tidak pernah lebih kecil
     * dari qty lama, jadi rental satu-unit tidak berubah. Slot tanpa SN tetap dilewati di bawah.
     */
    private function unitOnWallSlotCountForJobAdviceRoom($jaRoom, int $unitQuantity): int
    {
        $rentalId = $jaRoom->rental_product_id ?? null;
        if (! $rentalId) {
            return $unitQuantity;
        }

        try {
            $unitDetails = \App\Models\RentalDetail::where('master_rental_id', $rentalId)
                ->where(function ($q) {
                    $q->whereHas('productCategory', fn ($catQ) => $catQ->where('is_unit', true))
                        ->orWhereHas('productType', fn ($typeQ) => $typeQ->where('is_unit', true))
                        ->orWhereHas('masterProduct.productCategory', fn ($catQ) => $catQ->where('is_unit', true));
                })
                ->get();
        } catch (\Throwable $e) {
            return $unitQuantity;
        }

        if ($unitDetails->isEmpty()) {
            return $unitQuantity;
        }

        $roomQuantity = max($unitQuantity, 1);
        $slots = 0;
        foreach ($unitDetails as $detail) {
            $slots += max((int) ($detail->bom_rental_qty ?: $detail->quantity ?: 1), 1) * $roomQuantity;
        }

        return max($unitQuantity, $slots);
    }

    public function createUnitOnWallForCompletedRooms(JobSchedule $job): bool
    {
        $type = strtolower(trim((string) $job->type));
        if (! in_array($type, ['install', 'ir', 'install_free', 'install free', 'if', 'change', 'change_rental', 'change rental'], true)) {
            return false;
        }

        $jobAdvice = $job->jobAdvice;
        if (! $jobAdvice) {
            return false;
        }

        try {
            return (bool) $this->autoCreateUnitOnWall($job, $jobAdvice);
        } catch (\Throwable $e) {
            \Log::warning('Unit On Wall per room gagal dibuat', ['job_schedule_id' => $job->id, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Auto-create Unit On Wall when install job is completed
     *
     * "untuk unit yang sudah terpasang akan otomatis terdata di unit-on-walls"
     */
    private function autoCreateUnitOnWall(JobSchedule $installJob, $jobAdvice)
    {
        try {
            
            // Load job advice with rooms and relationships (support both Contract and Quotation)
            $jobAdvice->load([
                'customer',
                'rooms.contractRoom.room',
                'rooms.quotationRoom.room',
                'rooms.rentalProduct.rentalComponents.preferredProducts'
            ]);
            
            if (!$jobAdvice || !$jobAdvice->rooms || $jobAdvice->rooms->isEmpty()) {
                \Log::warning("No rooms found for Job Advice {$jobAdvice->job_advice_number}. Skipping Unit On Wall creation.");
                return false; // Return false if no rooms found
            }
            
            $unitsCreated = 0;
            $usedInventoryIssuingItemIds = []; // MOM: Track used items to prevent duplicates/reuse
            
            // MOM: Get specific rooms assigned to this job schedule to prevent duplicate/incorrect creation from other rooms in the same JA
            // FIX: Use pivot table (JobScheduleRoomRental) to get ALL assigned JA Rooms (multi-unit support)
            $jobScheduleRoomIds = $installJob->jobScheduleRooms()->pluck('id');
            $assignedJobAdviceRoomIds = \App\Models\JobScheduleRoomRental::whereIn('job_schedule_room_id', $jobScheduleRoomIds)
                ->pluck('job_advice_room_id')
                ->toArray();
            
            // Fallback for legacy (if pivot empty, use direct column)
            if (empty($assignedJobAdviceRoomIds)) {
                $assignedJobAdviceRoomIds = $installJob->jobScheduleRooms()->pluck('job_advice_room_id')->toArray();
            }
                
            \Log::info("Assigned Room IDs for this job: " . implode(', ', $assignedJobAdviceRoomIds));
            
            // Create Unit On Wall for each room in Job Advice
            foreach ($jobAdvice->rooms as $jaRoom) {
                // Skip if this room is NOT assigned to the current job schedule
                if (!empty($assignedJobAdviceRoomIds) && !in_array($jaRoom->id, $assignedJobAdviceRoomIds)) {
                    continue;
                }

                // MOM: Only create Unit On Wall for completed rooms in this job schedule
                // This prevents creating UOW for cancelled/unfinished rooms when cannot_complete_all_rooms is true
                $jsr = \App\Models\JobScheduleRoom::where('job_schedule_id', $installJob->id)
                    ->where('job_advice_room_id', $jaRoom->id)
                    ->first();

                if (!$jsr || $jsr->status !== \App\Models\JobScheduleRoom::STATUS_COMPLETED) {
                    continue;
                }

                $roomSource = null;
                $roomId = null;
                $roomName = null;

                if ($jaRoom->contractRoom && $jaRoom->contractRoom->room) {
                    $roomSource = 'contract';
                    $roomId = $jaRoom->contractRoom->room_id;
                    $roomName = $jaRoom->contractRoom->room->room_name ?? $jaRoom->room_name;
                } elseif ($jaRoom->quotationRoom && $jaRoom->quotationRoom->room) {
                    $roomSource = 'quotation';
                    $roomId = $jaRoom->quotationRoom->room_id;
                    $roomName = $jaRoom->quotationRoom->room->room_name ?? $jaRoom->room_name;
                } elseif ($jaRoom->room_id) {
                    $roomSource = 'direct';
                    $roomId = $jaRoom->room_id;
                    $roomName = $jaRoom->room_name;
                }

                if (!$roomId) {
                    \Log::warning("No room found for JA Room {$jaRoom->id}. Contract Room ID: " . ($jaRoom->contract_room_id ?? 'null') . ", Quotation Room ID: " . ($jaRoom->quotation_room_id ?? 'null') . ". Skipping.");
                    continue;
                }

                $rental = $jaRoom->rentalProduct;
                if (!$rental && $jaRoom->quotationRoom) {
                    $rental = $jaRoom->quotationRoom->rental ?? $jaRoom->quotationRoom->rentalProduct ?? null;
                }

                if (!$rental) {
                    \Log::warning("Rental not found for JA Room {$jaRoom->id}. Rental Product ID: " . ($jaRoom->rental_product_id ?? 'null') . ". Skipping.");
                    continue;
                }

                $rentalType = strtolower(trim((string) ($rental->rental_type ?? '')));
                if ($rentalType === 'refill_only') {
                    \Log::info("JA Room {$jaRoom->id}: Rental {$rental->rental_name} is refill-only. Skipping Unit On Wall creation.");
                    continue;
                }

                $productId = null;
                // QA "1 Rental banyak Qty": a room with qty N units needs N distinct serial
                // numbers, one per Unit On Wall row. $serialNumberIds/$serialNumberStrings are
                // ordered lists (index 0 → first unit, index 1 → second unit, ...) instead of
                // the old single $serialNumberId that silently reused one SN for every unit.
                $serialNumberIds = [];
                $serialNumberStrings = [];
                $unitQuantity = max(0, (int) ceil((float) ($jaRoom->operational_quantity ?? 0)));
                // QA 26 Nov 2026 (TestHIKDisp: Thermal + Dispenser, qty 1): rental yang BOM-nya
                // berisi lebih dari satu unit butuh satu Unit On Wall per unit fisik. Dulu dibatasi
                // qty rental saja, jadi unit kedua (A-8) tak pernah tercatat dan tak muncul di
                // Remove. Jumlah slot = qty x unit di BOM, sama dengan aturan APK.
                $unitQuantity = $this->unitOnWallSlotCountForJobAdviceRoom($jaRoom, $unitQuantity);
                $serialProductIds = [];

                // STEP 1: Prefer what the technician ACTUALLY scanned/verified in the
                // app (job_schedule_units) over what the warehouse merely issued (WI).
                // A unit "on wall" record must reflect the physical unit installed in
                // the field, not just the paperwork — the WI can differ from reality
                // (unit swap, technician error, partial issuance). Only registered
                // scans whose product is genuinely a Unit category count here; a
                // scanned Refill/Cleaner SN must never resolve a Unit's identity.
                // Collects ALL distinct scanned unit SNs (up to $unitQuantity), not just the
                // first one, so qty>1 rooms get one distinct SN per physical unit.
                if ($installJob) {
                    $scannedUnitRows = \DB::table('job_schedule_units')
                        ->where('job_schedule_id', $installJob->id)
                        ->where(function ($q) use ($jaRoom) {
                            $q->where('job_advice_room_id', $jaRoom->id)
                              ->orWhere('mac', 'LIKE', "%{$jaRoom->room_name}%"); // Fallback to room name match in mac field if room_id not set
                        })
                        ->orderByDesc('scanned_at')
                        ->get();

                    foreach ($scannedUnitRows as $scannedUnit) {
                        if (!$scannedUnit->mac || count($serialNumberIds) >= max(1, $unitQuantity)) {
                            continue;
                        }

                        $snRecord = \App\Models\SerialNumber::with('masterProduct.productCategory')
                            ->whereRaw('TRIM(serial_number) = ?', [trim((string) $scannedUnit->mac)])
                            ->first();

                        // Try fallback via MAC Address in units table
                        if (!$snRecord) {
                            $unitRecord = \DB::table('units')->where('mac', $scannedUnit->mac)->first();
                            if ($unitRecord && $unitRecord->serial_number) {
                                $snRecord = \App\Models\SerialNumber::with('masterProduct.productCategory')
                                    ->where('serial_number', $unitRecord->serial_number)
                                    ->first();
                            }
                        }

                        $isUnitScan = $snRecord && ($snRecord->masterProduct?->productCategory?->is_unit ?? false);
                        if ($isUnitScan && !in_array($snRecord->id, $serialNumberIds, true)) {
                            if (!$productId) {
                                $productId = $snRecord->master_product_id;
                            }
                            $serialNumberIds[] = $snRecord->id;
                            $serialNumberStrings[$snRecord->id] = $snRecord->serial_number;
                            $serialProductIds[$snRecord->id] = $snRecord->master_product_id;
                        }
                    }
                }

                // STEP 2: Fallback to what the warehouse issued (WI) — only used when
                // the technician never scanned enough valid unit SNs in the app (e.g. an
                // older job predating in-app scanning, an offline-completed job, or a
                // qty>1 room where only some units were scanned). Fills remaining slots
                // from every SN linked to the matching WI row (serialLinks pivot covers
                // qty>1 unit rows; falls back to serial_number_id for legacy single rows).
                if (count($serialNumberIds) < max(1, $unitQuantity)) {
                    $materialIssues = \App\Models\MaterialIssue::whereHas('jobAssignMaterialIssues.jobAssignSchedule', function ($q) use ($installJob) {
                        $q->where('job_schedule_id', $installJob->id);
                    })->pluck('issue_number')->toArray();

                    if (!empty($materialIssues)) {
                        $inventoryIssuingIds = \App\Models\InventoryIssuing::whereIn('reference_no', $materialIssues)
                            ->whereIn('status', ['processed', 'received', 'sent'])
                            ->pluck('id')
                            ->toArray();

                        if (!empty($inventoryIssuingIds)) {
                            $inventoryIssuingItems = \App\Models\InventoryIssuingItem::whereIn('inventory_issuing_id', $inventoryIssuingIds)
                                ->join('master_products as mp', 'inventory_issuing_items.product_id', '=', 'mp.id')
                                ->join('product_categories as pc', 'mp.product_category_id', '=', 'pc.id')
                                ->where('pc.is_unit', true)
                                ->whereNotNull('inventory_issuing_items.serial_number_id')
                                ->whereNotIn('inventory_issuing_items.id', $usedInventoryIssuingItemIds)
                                ->select('inventory_issuing_items.*')
                                ->with(['serialNumber', 'serialLinks.serialNumber'])
                                ->get();

                            $inventoryIssuingItem = $inventoryIssuingItems->first(function ($item) use ($roomName) {
                                if (!$roomName) {
                                    return true;
                                }

                                return str_contains(strtolower($item->notes ?? ''), strtolower(trim($roomName)));
                            }) ?? $inventoryIssuingItems->first();

                            if ($inventoryIssuingItem) {
                                $productId = $productId ?: $inventoryIssuingItem->product_id;

                                $candidateSerials = $inventoryIssuingItem->serialLinks->pluck('serialNumber')->filter();
                                if ($candidateSerials->isEmpty() && $inventoryIssuingItem->serialNumber) {
                                    $candidateSerials = collect([$inventoryIssuingItem->serialNumber]);
                                }

                                foreach ($candidateSerials as $candidateSerial) {
                                    if (count($serialNumberIds) >= max(1, $unitQuantity)) {
                                        break;
                                    }
                                    if (in_array($candidateSerial->id, $serialNumberIds, true)) {
                                        continue;
                                    }
                                    // Klien 6 Des 2026 (#13b): unit sisa yang sudah diantre ke
                                    // Inventory Receiving (status pending) tidak terpasang di sini.
                                    if ($candidateSerial->status === 'pending' && $candidateSerial->inventory_receiving_id) {
                                        continue;
                                    }
                                    $serialNumberIds[] = $candidateSerial->id;
                                    $serialNumberStrings[$candidateSerial->id] = $candidateSerial->serial_number;
                                    $serialProductIds[$candidateSerial->id] = $candidateSerial->master_product_id ?? null;
                                }

                                $usedInventoryIssuingItemIds[] = $inventoryIssuingItem->id;
                            }
                        }
                    }
                }

                // STEP 4: Fallback to Material Issue Items (if no inventory issuing items found)
                if (!$productId) {
                    
                    // Use join instead of whereHas for better performance and reliability
                    $materialIssueItems = \App\Models\MaterialIssueItem::whereHas('materialIssue.jobAssignMaterialIssues.jobAssignSchedule', function($q) use ($installJob) {
                        $q->where('job_schedule_id', $installJob->id);
                    })
                    ->join('master_products as mp', 'material_issue_items.product_id', '=', 'mp.id')
                    ->join('product_categories as pc', 'mp.product_category_id', '=', 'pc.id')
                    ->where('pc.is_unit', true) // Only unit products, not liquids/cleaners
                    ->where(function($query) use ($roomName) {
                        // Match by room name if available
                        if ($roomName) {
                            $query->where('material_issue_items.room_name', $roomName);
                        }
                    })
                    ->select('material_issue_items.*') // Select only material_issue_items columns
                    ->with(['product.productType'])
                    ->first();
                    
                    if ($materialIssueItems && $materialIssueItems->product_id) {
                        $productId = $materialIssueItems->product_id;
                    } else {
                        // Try without room filter
                        $materialIssueItems = \App\Models\MaterialIssueItem::whereHas('materialIssue.jobAssignMaterialIssues.jobAssignSchedule', function($q) use ($installJob) {
                            $q->where('job_schedule_id', $installJob->id);
                        })
                        ->join('master_products as mp', 'material_issue_items.product_id', '=', 'mp.id')
                        ->join('product_categories as pc', 'mp.product_category_id', '=', 'pc.id')
                        ->where('pc.is_unit', true) // Only unit products
                        ->select('material_issue_items.*') // Select only material_issue_items columns
                        ->with(['product.productType'])
                        ->first();
                        
                        if ($materialIssueItems && $materialIssueItems->product_id) {
                            $productId = $materialIssueItems->product_id;
                        }
                    }
                }
                
                // Skip if no product found (MUST come from material issue items or inventory issuing items)
                // We DO NOT fallback to rental_components anymore - product MUST be from what was actually issued
                if (!$productId) {
                    \Log::warning("JA Room {$jaRoom->id}: No unit product found from material issue items or inventory issuing items for Rental {$rental->rental_name}. Skipping Unit On Wall creation.");
                    \Log::warning("JA Room {$jaRoom->id}: NOTE: Unit On Wall can only be created if unit product exists in material issue items (from what was actually issued).");
                    continue;
                }
                
                // Verify product is actually a unit (double-check by querying database directly)
                $product = \App\Models\MasterProduct::with('productType')->find($productId);
                
                // Also check directly from database using join to be absolutely sure
                $productTypeCheck = \DB::table('master_products as mp')
                    ->join('product_categories as pc', 'mp.product_category_id', '=', 'pc.id')
                    ->where('mp.id', $productId)
                    ->select('pc.is_unit', 'pc.name as product_type_name')
                    ->first();
                
                $isUnitFromDB = $productTypeCheck && $productTypeCheck->is_unit == 1;
                $isUnitFromRelationship = $product && $product->productType && $product->productType->is_unit;
                $isUnit = $isUnitFromDB || $isUnitFromRelationship;
                
                if (!$product || !$isUnit) {
                    \Log::warning("JA Room {$jaRoom->id}: Product ID {$productId} is not a unit (is_unit = false). Skipping Unit On Wall creation.");
                    continue;
                }
                
                // Serial number should already be found from inventory_issuing_items above
                // MANDATORY FIX: Skip if no serial number found.
                // Creating UnitOnWall without SN causes data corruption and makes it hard to track assets.
                if (empty($serialNumberIds)) {
                    \Log::warning("JA Room {$jaRoom->id}: ⚠️ No serial number found from verified inventory issuing items/materials for product {$productId}. Unit On Wall creation SKIPPED to prevent data corruption.");
                    continue;
                }

                // Create Unit On Wall for paid + free quantity from the JA source line.
                // QA "1 Rental banyak Qty": one distinct SN per physical unit — $quantity units
                // need $quantity SNs. If fewer SNs were resolved than the qty, only that many
                // units are created (rest logged, same "skip to prevent corruption" principle
                // as the old single-SN guard above, now applied per-unit instead of per-room).
                $quantity = $unitQuantity;

                // Get company_name
                $companyName = $installJob->company_name ?? null;
                if (!$companyName && $jobAdvice->customer) {
                    $companyName = $jobAdvice->customer->name ?? null;
                }
                if (!$companyName) {
                    $companyName = 'N/A'; // Fallback value
                }

                for ($i = 0; $i < $quantity; $i++) {
                    $unitSerialNumberId = $serialNumberIds[$i] ?? null;
                    if (!$unitSerialNumberId) {
                        \Log::warning("JA Room {$jaRoom->id}: ⚠️ Unit #" . ($i + 1) . "/{$quantity} has no distinct serial number resolved (only " . count($serialNumberIds) . " SN found). Skipping this unit to prevent data corruption.");
                        continue;
                    }
                    $unitSerialNumberString = $serialNumberStrings[$unitSerialNumberId] ?? null;

                    // Check if Unit On Wall already exists for this exact SN in this room/rental.
                    $existingUnit = \App\Models\UnitOnWall::where('room_id', $roomId)
                        ->where('rental_id', $rental->id)
                        ->where('building_id', $installJob->building_id)
                        ->whereIn('status', ['active', 'installed', 'on_wall', 'on wall', 'onwall'])
                        ->where('serial_number_id', $unitSerialNumberId)
                        ->first();

                    if ($existingUnit) {
                        // Same physical unit already on the wall — nothing to do for this slot.
                        continue;
                    }

                    $unitData = [
                        'customer_id' => $jobAdvice->customer_id,
                        // Store the real owner of this physical unit. One room can hold units
                        // from several contracts, so the contract must never be re-guessed later
                        // from customer + room alone.
                        'contract_id' => $jobAdvice->contract_id,
                        'contract_room_id' => $jaRoom->contract_room_id,
                        'install_job_schedule_id' => $installJob->id,
                        'building_id' => $installJob->building_id,
                        'room_id' => $roomId,
                        'rental_id' => $rental->id,
                        // Rental multi-unit (Thermal + Dispenser): tiap unit memakai produk SN-nya sendiri.
                        'product_id' => $unitProductId = ($serialProductIds[$unitSerialNumberId] ?? null) ?: $productId,
                        'serial_number_id' => $unitSerialNumberId,
                        'serial_number' => $unitSerialNumberString, // Add serial_number string field
                        'install_date' => $installJob->schedule_date ?? now()->toDateString(),
                        'status' => 'active',
                        'notes' => "Auto-created from Install Job {$installJob->job_number}. JA: {$jobAdvice->job_advice_number} ({$roomSource})",
                        'company_name' => $companyName,
                        'room_name' => $roomName ?? 'N/A',
                        'rental_name' => $rental->rental_name ?? $jaRoom->rental_name ?? 'N/A',
                        'product_name' => \App\Models\MasterProduct::find($unitProductId)->name ?? 'N/A', // Add product_name
                        // Pak Hengky 24 Des 2026: pembuatnya orang yang menyelesaikan job, bukan user pertama (Administrator).
                        'created_by' => auth()->id() ?? \App\Models\User::first()?->id,
                        'updated_by' => auth()->id() ?? \App\Models\User::first()?->id,
                    ];

                    $unit = \App\Models\UnitOnWall::create($unitData);

                    // QA 25 Nov 2026: tab History Unit On Wall hanya berisi job remove; pemasangan
                    // tidak pernah dicatat. Catat sebagai riwayat install.
                    $this->recordUnitOnWallHistory($unit, 'install', $installJob, "Unit installed by job {$installJob->job_number} (JA {$jobAdvice->job_advice_number}).");

                    // Update serial number status
                    $serialNumber = \App\Models\SerialNumber::find($unitSerialNumberId);
                    if ($serialNumber) {
                        $serialNumber->update([
                            'status' => 'in_use', // Update main status field
                            'location_type' => 'customer', // Set location type to customer (installed at customer location)
                            'location_id' => $jobAdvice->customer_id, // Set customer ID as location
                        ]);
                    }

                    $unitsCreated++;
                    \Log::info("Auto-created Unit On Wall {$unit->id} for Install Job {$installJob->job_number}, JA {$jobAdvice->job_advice_number}" . ($unitSerialNumberString ? " with serial number {$unitSerialNumberString}" : " without serial number"));
                }
            }
            
            if ($unitsCreated > 0) {
                return true; // Return true if at least one unit was created
            } else {
                return false; // Return false if no unit was created
            }
            
        } catch (\Exception $e) {
            \Log::error("Failed to auto-create Unit On Wall for Install Job {$installJob->job_number}: " . $e->getMessage());
            // Don't throw - non-critical error
            return false; // Return false on error
        }
    }

    /**
     * Check if remove job should skip invoice generation
     * MOM8: "untuk remove job dari install free atau trial jangan generate invoice"
     * 
     * Logic:
     * - remove_free / remove free → ALWAYS skip invoice (from Install Free, no contract)
     * - remove → Check if from Install Free Job Advice, if yes skip invoice
     */
    private function isRemoveJobFromInstallFree(JobSchedule $removeJob, $jobAdvice): bool
    {
        $jobTypeLower = strtolower($removeJob->type);
        
        // CASE 1: Job type is 'remove_free' or 'remove free' → ALWAYS skip invoice
        // These are auto-generated from Install Free jobs, no invoice needed
        if ($jobTypeLower === 'remove_free' || $jobTypeLower === 'remove free') {
            \Log::info("Remove Job Schedule {$removeJob->job_number} is REMOVE FREE type - skipping invoice generation");
            return true;
        }
        
        // CASE 2: Job type is 'remove' (regular) → Check if from Install Free context
        if ($jobTypeLower === 'remove') {
            // Check Job Advice TYPE to see if original install was install free
            // If Job Advice type is install_free, this remove should also skip invoice
            if ($jobAdvice && $jobAdvice->type) {
                $jaTypeLower = strtolower(trim($jobAdvice->type));
                if ($jaTypeLower === 'install_free' || $jaTypeLower === 'install free') {
                    \Log::info("Remove Job Schedule {$removeJob->job_number} is from INSTALL FREE Job Advice (type: '{$jobAdvice->type}') - skipping invoice generation");
                    return true;
                }
            }
            
            // Regular remove from Contract - can generate invoice
            \Log::info("Remove Job Schedule {$removeJob->job_number} is regular REMOVE (type: '{$removeJob->type}') - invoice generation allowed");
            return false;
        }
        
        // Other job types - not a remove job
        return false;
    }

    /**
     * Check if install job is free or trial
     * MOM8: "untuk JA yang install free atau trial jangan generate invoice"
     */
    private function isInstallFreeOrTrial(JobSchedule $jobSchedule, $jobAdvice): bool
    {
        // Check if job type is any install type
        $installTypes = ['install', 'Install', 'Install Free', 'install_free'];
        if (!in_array($jobSchedule->type, $installTypes)) {
            return false;
        }
        
        // CRITICAL: Check Job Advice TYPE first (most important check)
        // Job Advice type can be "install_free" or "Install Free" (case insensitive)
        if ($jobAdvice && $jobAdvice->type) {
            $jaTypeLower = strtolower(trim($jobAdvice->type));
            if ($jaTypeLower === 'install_free' || $jaTypeLower === 'install free') {
                return true;
            }
        }
        
        return false;
    }

    /**
     * Auto-remove/hide Unit On Wall when remove job is completed
     * 
     * "ketika remove job sudah selesai, unit on wall akan otomatis ter-hide/removed"
     */
    private function autoRemoveUnitOnWall(JobSchedule $removeJob, $jobAdvice)
    {
        try {
            
            // Load job advice with rooms and relationships
            $jobAdvice->load([
                'rooms.contractRoom.room',
                'rooms.rentalProduct'
            ]);
            
            if (!$jobAdvice || !$jobAdvice->rooms || $jobAdvice->rooms->isEmpty()) {
                \Log::warning("No rooms found for Job Advice {$jobAdvice->job_advice_number}. Skipping Unit On Wall removal.");
                return;
            }
            
            $unitsRemoved = 0;
            
            // MOM: Get specific rooms assigned to this job schedule to prevent incorrect removal
            // FIX: Use pivot table (JobScheduleRoomRental) to get ALL assigned JA Rooms (multi-unit support)
            $jobScheduleRoomIds = $removeJob->jobScheduleRooms()->pluck('id');
            $assignedJobAdviceRoomIds = \App\Models\JobScheduleRoomRental::whereIn('job_schedule_room_id', $jobScheduleRoomIds)
                ->pluck('job_advice_room_id')
                ->toArray();
            
            // Fallback for legacy (if pivot empty, use direct column)
            if (empty($assignedJobAdviceRoomIds)) {
                $assignedJobAdviceRoomIds = $removeJob->jobScheduleRooms()->pluck('job_advice_room_id')->toArray();
            }
                
            \Log::info("Assigned Room IDs for this removal job: " . implode(', ', $assignedJobAdviceRoomIds));
            
            $renewalSourceContract = $this->resolveRenewalSourceContractForJobAdvice($jobAdvice);
            $installJobSns = $this->getInstalledSerialNumberIdsForRemoveJob($removeJob, $jobAdvice, $renewalSourceContract);
            $recordedUnitOnWallIds = $this->unitOnWallIdsRecordedByRemoveJob($removeJob);

            if ($renewalSourceContract && empty($installJobSns)) {
                \Log::warning("Remove Job {$removeJob->job_number}: Renewal source contract {$renewalSourceContract->contract_number} has no installed SNs available. Skipping Unit On Wall auto-remove to avoid removing unrelated units.");
                return;
            }

            // Remove/hide Unit On Wall for each room in Job Advice
            foreach ($jobAdvice->rooms as $jaRoom) {
                // Skip if this room is NOT assigned to the current job schedule
                if (!empty($assignedJobAdviceRoomIds) && !in_array($jaRoom->id, $assignedJobAdviceRoomIds)) {
                    continue;
                }
                
                // Get room data - support both Contract and Quotation
                $roomId = null;
                
                if ($jaRoom->contractRoom && $jaRoom->contractRoom->room) {
                    $roomId = $jaRoom->contractRoom->room_id;
                } elseif ($jaRoom->quotationRoom && $jaRoom->quotationRoom->room) {
                    $roomId = $jaRoom->quotationRoom->room_id;
                } elseif ($jaRoom->room_id) {
                    $roomId = $jaRoom->room_id;
                }
                
                if (!$roomId) {
                    \Log::warning("No room found for JA Room {$jaRoom->id}. Skipping.");
                    continue;
                }
                
                // Get rental data
                $rental = $jaRoom->rentalProduct;
                if (!$rental) {
                    \Log::warning("Rental not found for JA Room {$jaRoom->id}. Skipping.");
                    continue;
                }
                
                // Find active Unit On Wall for this room and rental
                $unitsQuery = \App\Models\UnitOnWall::where('room_id', $roomId)
                    ->where('rental_id', $rental->id)
                    ->where('building_id', $removeJob->building_id)
                    ->whereIn('status', ['active', 'installed', 'on_wall', 'on wall', 'onwall']);
                
                // MOM: Apply strict SN filter if available to prevent removing units from other jobs
                if (!empty($installJobSns)) {
                    $unitsQuery->whereIn('serial_number_id', $installJobSns);
                }

                // A manually created Remove JA has no Install job of its own, so $installJobSns
                // is empty and the room+rental filter above is all that is left - and a room can
                // hold units from several contracts at once (QA room 460: 8 active units across
                // contracts SBY-CA/26-08/0007..0010, all rental_id 4). Without this scope a
                // Remove job for a 2-unit contract marked all 8 removed and queued all 8 into
                // one Inventory Receiving.
                $this->scopeUnitOnWallsToContracts(
                    $unitsQuery,
                    $this->removeJobContractIds($jobAdvice, $renewalSourceContract)
                );

                $units = $unitsQuery->orderBy('id')->get();

                // The technician says which units actually came off the wall - the Remove
                // job's job_schedule_units rows. Honour that over the room+rental match:
                // a room can hold several units of the SAME rental and only some of them
                // may be leaving. QA 6 Sep 2026, SBY-RV/26-09/0006 (auto-created by the
                // Change Rental on SBY-CA/26-09/0003) recorded exactly one unit,
                // DW300B2606024 / Unit On Wall 77, yet BOTH units of the room were marked
                // removed and queued into Inventory Receiving SBY-IRC/26-09/0009.
                if (!empty($recordedUnitOnWallIds)) {
                    $recorded = $units->whereIn('id', $recordedUnitOnWallIds)->values();

                    // Only narrow when this room is one the technician reported on. An empty
                    // intersection means the records belong to another room of the same job,
                    // and must not silently cancel this room's removal.
                    if ($recorded->isNotEmpty()) {
                        $units = $recorded;
                    }
                }

                // Backstop for a Remove job nobody reported units on (auto-completed RVs):
                // never take more units than the room asked for. A row carrying no quantity
                // at all keeps the old "remove everything that matches" behaviour, which is
                // what contract termination relies on.
                $declaredQuantity = (int) ($jaRoom->quantity ?? 0);
                // #24 (6 Des 2026): baris JA Remove kini diambil dari rental kontrak, jadi
                // quantity = qty berbayar saja. Unit free rental itu ikut dicopot juga.
                if ($declaredQuantity > 0
                    && in_array(strtolower(str_replace(' ', '_', trim((string) $jobAdvice->type))), ['remove', 'removal'], true)) {
                    $declaredQuantity += (int) ceil((float) ($jaRoom->qty_free ?? 0));
                }
                if ($declaredQuantity > 0 && $units->count() > $declaredQuantity) {
                    \Log::info("Remove Job {$removeJob->job_number}: JA Room {$jaRoom->id} asks for {$declaredQuantity} unit(s) but {$units->count()} matched; taking the oldest {$declaredQuantity}.");
                    $units = $units->take($declaredQuantity)->values();
                }

                if ($units->isEmpty()) {
                    \Log::warning("Remove Job {$removeJob->job_number}: no active Unit On Wall matched for JA Room {$jaRoom->id} (room_id={$roomId}, rental_id={$rental->id}, building_id={$removeJob->building_id}, SN filter=" . (empty($installJobSns) ? 'none' : implode(',', $installJobSns)) . "). Nothing removed/queued for this room.");
                    continue;
                }
                
                // Update status to 'removed' for each unit
                foreach ($units as $unit) {
                    $unit->update([
                        'status' => 'removed',
                        'notes' => ($unit->notes ?? '') . "\n\n[SYSTEM AUTO-REMOVED at " . now()->format('Y-m-d H:i:s') . "] " . 
                                  "Unit removed after Remove Job {$removeJob->job_number} completed. JA: {$jobAdvice->job_advice_number}",
                        'updated_by' => \App\Models\User::first()?->id ?? null
                    ]);
                    
                    $sn = $unit->serial_number_id
                        ? \App\Models\SerialNumber::find($unit->serial_number_id)
                        : null;

                    $this->queueRemovedUnitReceiving($removeJob, $unit, $sn);

                    try {
                        \App\Models\UnitOnWallHistory::create([
                            'unit_on_wall_id' => $unit->id,
                            'action' => 'remove',
                            'customer_id' => $unit->customer_id,
                            'customer_name' => $unit->company_name ?? ($unit->customer?->name),
                            'location' => $unit->room_name,
                            'action_date' => now(),
                            'technician_id' => $removeJob->assigned_technician_id,
                            'technician_name' => $removeJob->assignedTechnician?->name,
                            'job_schedule_id' => $removeJob->id,
                            'job_schedule_number' => $removeJob->job_number,
                            'notes' => "Unit removed and queued to Inventory Receiving. Warehouse must finalize RR before stock/SN is available. [SYSTEM AUTO-REMOVED]",
                            'created_by' => \Auth::id() ?? \App\Models\User::first()?->id ?? null
                        ]);
                    } catch (\Exception $e) {
                        \Log::warning("Could not record Unit On Wall History: " . $e->getMessage());
                    }
                    
                    $unitsRemoved++;
                }
            }
            
            if ($unitsRemoved > 0) {
            }
            
            return $unitsRemoved;
            
        } catch (\Exception $e) {
            \Log::error("Failed to auto-remove Unit On Wall for Remove Job {$removeJob->job_number}: " . $e->getMessage());
            // Don't throw - non-critical error
        }
    }

    /**
     * Unit On Wall ids the technician actually reported taking down on this Remove job.
     *
     * job_schedule_units carries either the unit_on_wall_id directly or the serial number
     * the technician scanned (the `mac` column stores an SN, not a MAC). Both are resolved
     * so a partially emptied room only loses the units that really came off the wall.
     *
     * @return array<int, int>
     */
    private function unitOnWallIdsRecordedByRemoveJob(JobSchedule $removeJob): array
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('job_schedule_units')) {
            return [];
        }

        $rows = DB::table('job_schedule_units')
            ->where('job_schedule_id', $removeJob->id)
            ->get(['unit_on_wall_id', 'mac']);

        if ($rows->isEmpty()) {
            return [];
        }

        $unitIds = $rows->pluck('unit_on_wall_id')->filter()->map(fn ($id) => (int) $id)->all();

        $serials = $rows->pluck('mac')
            ->map(fn ($mac) => trim((string) $mac))
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (! empty($serials)) {
            $serialBackedIds = \App\Models\UnitOnWall::whereIn('serial_number_id', function ($query) use ($serials) {
                $query->select('id')->from('serial_numbers')->whereIn('serial_number', $serials);
            })->pluck('id')->map(fn ($id) => (int) $id)->all();

            $unitIds = array_merge($unitIds, $serialBackedIds);
        }

        return array_values(array_unique($unitIds));
    }

    private function queueRemovedUnitReceiving(JobSchedule $removeJob, \App\Models\UnitOnWall $unit, ?\App\Models\SerialNumber $serialNumber): void
    {
        $productId = $serialNumber?->master_product_id ?: $unit->product_id;
        if (!$productId) {
            \Log::warning("Remove Job {$removeJob->job_number}: cannot create RR item for Unit On Wall {$unit->id} because product is missing.");
            return;
        }

        $warehouse = $this->resolveRemoveUnitReceivingWarehouse($removeJob, $serialNumber, true);
        if (!$warehouse || !$warehouse->branch_id) {
            \Log::warning("Remove Job {$removeJob->job_number}: cannot create RR because warehouse/branch cannot be resolved.", [
                'unit_on_wall_id' => $unit->id,
                'serial_number_id' => $serialNumber?->id,
            ]);
            return;
        }

        $receivingNotePrefix = "Auto-return dari Remove Job {$removeJob->job_number}";
        $receiving = \App\Models\InventoryReceiving::where('reference_no', $removeJob->job_number)
            ->where('notes', 'like', $receivingNotePrefix . '%')
            ->where('status', 'pending')
            ->latest('id')
            ->first();

        if (!$receiving) {
            $receivingNumber = app(\App\Services\DocumentNumberService::class)
                ->generate('inventory_receiving', warehouseId: $warehouse->id);

            $receiving = \App\Models\InventoryReceiving::create([
                'receiving_number' => $receivingNumber,
                'reference_no' => $removeJob->job_number,
                'branch_id' => $warehouse->branch_id,
                'received_from' => \Auth::id(),
                'received_by_old' => null,
                'schedule_date' => now()->toDateString(),
                'status' => 'pending',
                'notes' => $receivingNotePrefix . ' (Unit remove menunggu penerimaan gudang).',
                'created_by' => \Auth::id(),
                'updated_by' => \Auth::id(),
            ]);
        }

        if ($serialNumber) {
            $serialNumber->update([
                'status' => 'pending',
                'location_type' => 'technician',
                'location_id' => \Auth::id(),
                'warehouse_id' => $warehouse->id,
                'inventory_receiving_id' => $receiving->id,
                'notes' => ($serialNumber->notes ? $serialNumber->notes . "\n" : '')
                    . "Queued to RR {$receiving->receiving_number} from Remove Job {$removeJob->job_number}.",
                'updated_by' => \Auth::id(),
            ]);
        }

        $itemNotes = "Auto-return dari Remove Job {$removeJob->job_number} (Product {$productId})";
        $item = \App\Models\InventoryReceivingItem::firstOrCreate(
            [
                'inventory_receiving_id' => $receiving->id,
                'master_product_id' => $productId,
                'notes' => $itemNotes,
            ],
            [
                'quantity' => 0,
                'quantity_received' => 0,
            ]
        );

        $linkedSerialCount = \App\Models\SerialNumber::where('inventory_receiving_id', $receiving->id)
            ->where('master_product_id', $productId)
            ->count();

        $queuedQty = $serialNumber
            ? $linkedSerialCount
            : ((int) $item->quantity + 1);
        $newQuantity = max(1, (int) $queuedQty);

        // Item 22 (MARS-IRC/26-12/0009): SN unit remove sudah terpasang ke receiving ini, jadi
        // Qty Received = jumlah SN terpasang (maks. quantity), sama seperti scan manual
        // (InventoryReceivingController::syncReceivedQuantitiesForProduct) dan fix Inventory
        // Transfer 9a67d04. Dulu ditulis 0 sehingga layar menampilkan Qty Received kosong.
        // Stok tetap baru bertambah saat Finalize, yang menyinkronkan ulang dari jumlah SN.
        $newQuantityReceived = $linkedSerialCount > 0
            ? min($newQuantity, $linkedSerialCount)
            : 0;

        if ((int) $item->quantity !== (int) $queuedQty
            || (float) $item->quantity_received !== (float) $newQuantityReceived) {
            $item->update([
                'quantity' => $newQuantity,
                'quantity_received' => $newQuantityReceived,
            ]);
        }
    }

    /**
     * Record the warehouse-out side of a mobile "Ganti Unit" (swap serial number) action.
     * The technician has already physically installed the replacement unit by the time this
     * runs, so — unlike a normal Material Assign issuing that's prepared ahead of the visit —
     * this is retroactive documentation: the Inventory Issuing is created already fully
     * issued, not 'pending'. Mirrors queueRemovedUnitReceiving()'s warehouse-in counterpart
     * for the old unit being swapped out.
     *
     * status must be 'sent' ("Material Issued" — see InventoryIssuing::getStatusTextAttribute()),
     * not 'issued': inventory_issuings.status is a DB enum limited to pending/processed/sent/
     * received/cancelled. Confirmed live (20 Aug 2026, job SBY-IR/26-08/0009): the earlier
     * 'issued' value silently failed the insert with "Data truncated for column 'status'"
     * every time, which is exactly why no Inventory Issuing record ever appeared for the new
     * serial number even after the shared-try/catch fix.
     */
    private function queueSwappedUnitIssuing(JobSchedule $job, \App\Models\SerialNumber $newSerialNumber): void
    {
        $productId = $newSerialNumber->master_product_id;
        if (!$productId) {
            \Log::warning("Job {$job->job_number}: cannot create swap-unit Inventory Issuing for Serial Number {$newSerialNumber->id} because product is missing.");
            return;
        }

        $warehouse = $this->resolveRemoveUnitReceivingWarehouse($job, $newSerialNumber);
        if (!$warehouse || !$warehouse->branch_id) {
            \Log::warning("Job {$job->job_number}: cannot create swap-unit Inventory Issuing because warehouse/branch cannot be resolved.", [
                'serial_number_id' => $newSerialNumber->id,
            ]);
            return;
        }

        $issuingNotePrefix = "Auto-generated: Ganti Unit via aplikasi teknisi pada Job {$job->job_number}";
        $existing = \App\Models\InventoryIssuing::where('reference_no', $job->job_number)
            ->where('remarks', 'like', $issuingNotePrefix . '%')
            ->whereHas('items', function ($query) use ($newSerialNumber) {
                $query->where('serial_number_id', $newSerialNumber->id);
            })
            ->first();
        if ($existing) {
            return;
        }

        // Ganti Unit is now offered on Complain jobs too, and those DO go through Material
        // Assign: the replacement unit is handed to the technician by the warehouse before
        // it is swapped in. Writing a second Inventory Issuing for the same physical unit
        // would make it look issued twice on every issuing report. Stock is unaffected
        // either way - this method only ever wrote paperwork - but the duplicate is real,
        // so when the warehouse already issued this serial number for this job, leave it be.
        if ($this->serialNumberAlreadyIssuedForJob($job, $newSerialNumber)) {
            \Log::info("Job {$job->job_number}: swap-unit Inventory Issuing skipped for SN {$newSerialNumber->serial_number} - already issued to this job via Material Assign.");

            return;
        }

        $issuingNumber = app(\App\Services\DocumentNumberService::class)
            ->generate('inventory_issuing', warehouseId: $warehouse->id);

        $assignedReceiverId = $job->assigned_technician_id ?: \Auth::id();

        $issuing = \App\Models\InventoryIssuing::create([
            'issuing_number' => $issuingNumber,
            'branch_id' => $warehouse->branch_id,
            'warehouse_id' => $warehouse->id,
            'issue_date' => now()->toDateString(),
            'reference_no' => $job->job_number,
            'requested_by' => \Auth::id(),
            'issued_by' => \Auth::id(),
            'received_by' => $assignedReceiverId,
            'status' => 'sent',
            'remarks' => "{$issuingNotePrefix} (unit sudah terpasang di lapangan, SN {$newSerialNumber->serial_number}).",
            'issued_at' => now(),
            'received_at' => now(),
            'created_by' => \Auth::id(),
            'updated_by' => \Auth::id(),
        ]);

        $issuing->items()->create([
            'product_id' => $productId,
            'serial_number_id' => $newSerialNumber->id,
            'quantity_requested' => 1,
            'quantity_issued' => 1,
            'quantity_received' => 1,
            'unit_price' => 0,
            'total_price' => 0,
            'notes' => "Ganti Unit: SN {$newSerialNumber->serial_number}",
            'created_by' => \Auth::id(),
            'updated_by' => \Auth::id(),
        ]);
    }

    /**
     * Serial numbers issued to this job via Swap Unit (queueSwappedUnitIssuing()), for
     * display on the Job Schedule "Serial Numbers" tab. Each swap issuing item points at
     * exactly one already-known unit (no batch/pointer resolution needed), so read
     * serial_number_id directly.
     */
    /**
     * Did the warehouse already hand this serial number to this job through the normal
     * Material Assign flow? Reuses the Material Issue -> Inventory Issuing resolution the
     * Remove job uses, so batch-linked rows are matched the same way as direct ones.
     */
    private function serialNumberAlreadyIssuedForJob(JobSchedule $job, \App\Models\SerialNumber $serialNumber): bool
    {
        // This is a de-duplication check, not a correctness gate: if the Material Assign trail
        // cannot be read, fall through to the original behaviour and write the issuing. Same
        // Schema::hasTable() guarding as getSerialNumberIdsFromInventoryIssuingReferences()
        // below, which exists because callers reach this code with partial schemas.
        foreach (['material_issues', 'job_assign_material_issues', 'job_assign_schedules'] as $table) {
            if (! \Illuminate\Support\Facades\Schema::hasTable($table)) {
                return false;
            }
        }

        $materialIssueNumbers = \App\Models\MaterialIssue::whereHas('jobAssignMaterialIssues.jobAssignSchedule', function ($query) use ($job) {
            $query->where('job_schedule_id', $job->id);
        })
            ->pluck('issue_number')
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (empty($materialIssueNumbers)) {
            return false;
        }

        return in_array(
            (int) $serialNumber->id,
            $this->getSerialNumberIdsFromInventoryIssuingReferences($materialIssueNumbers),
            true
        );
    }

    private function resolveSwapIssuedSerialNumbersForJob(JobSchedule $jobSchedule): \Illuminate\Support\Collection
    {
        if (! $jobSchedule->job_number) {
            return collect();
        }

        $fromIssuing = \App\Models\InventoryIssuingItem::whereHas('inventoryIssuing', function ($query) use ($jobSchedule) {
            $query->where('reference_no', $jobSchedule->job_number)
                ->where('status', 'sent')
                ->where('remarks', 'like', 'Auto-generated: Ganti Unit%');
        })
            ->whereNotNull('serial_number_id')
            ->with('serialNumber.masterProduct.productType', 'serialNumber.warehouse')
            ->get()
            ->pluck('serialNumber')
            ->filter();

        // QA 29 Nov 2026: unit yang sudah diserahkan gudang ke teknisi lewat Inventory Issuing
        // tidak dibuatkan issuing "Ganti Unit" lagi, jadi SN-nya diambil dari riwayat swap job ini.
        $fromHistory = collect();
        if (\Illuminate\Support\Facades\Schema::hasTable('unit_on_wall_histories')) {
            $swappedIn = UnitOnWallHistory::where('job_schedule_id', $jobSchedule->id)
                ->where('action', 'swap')
                ->get(['metadata'])
                ->map(fn ($row) => $row->metadata['serial_number_after'] ?? null)
                ->filter()
                ->unique()
                ->values();
            if ($swappedIn->isNotEmpty()) {
                $fromHistory = \App\Models\SerialNumber::whereIn('serial_number', $swappedIn->all())
                    ->with('masterProduct.productType', 'warehouse')
                    ->get();
            }
        }

        return $fromIssuing->concat($fromHistory)->unique('id')->values();
    }

    private function resolveRemoveUnitReceivingWarehouse(JobSchedule $removeJob, ?\App\Models\SerialNumber $serialNumber, bool $returnToBuildingBranch = false): ?\App\Models\Warehouse
    {
        $branchId = $removeJob->building?->branch_id ?? $removeJob->branch_id;

        if ($serialNumber?->warehouse_id) {
            $warehouse = \App\Models\Warehouse::where('id', $serialNumber->warehouse_id)
                ->where('is_active', true)
                ->first();

            // Pak Hengky 12 Des 2026: unit Remove masuk gudang cabang building (teknisi bisa
            // tugas lintas cabang). Gudang asal SN hanya dipakai bila ada di cabang building.
            if ($warehouse && (! $returnToBuildingBranch || ! $branchId || (int) $warehouse->branch_id === (int) $branchId)) {
                return $warehouse;
            }
        }

        // No usable SN warehouse: the unit goes to the branch's Gudang Default.
        $warehouseResolver = app(\App\Services\Warehouse\BranchWarehouseResolver::class);
        if ($branchId) {
            $warehouse = $warehouseResolver->findDefaultForBranch($branchId);

            if ($warehouse) {
                return $warehouse;
            }
        }

        $teamBranchId = $removeJob->jobAssignSchedules()->with('team')->first()?->team?->branch_office;
        if ($teamBranchId) {
            return $warehouseResolver->findDefaultForBranch($teamBranchId);
        }

        return null;
    }

    /**
     * Auto-update last_service_date in UnitOnWall when service job is completed
     * 
     * "pada http://localhost:8000/warehouse/unit-on-walls/6 ada last service date, 
     *  itu adalah kapan job schedule job service terakhir di lakukan untuk unit itu, 
     *  akan tercatat di sana."
     */
    /**
     * Catat satu baris riwayat Unit On Wall (install / service) untuk job ini, sekali saja per
     * (unit, aksi, job). Gagal mencatat riwayat tidak boleh menggagalkan penyelesaian job.
     */
    private function recordUnitOnWallHistory(UnitOnWall $unit, string $action, JobSchedule $job, string $notes, ?string $actionDate = null): void
    {
        try {
            $exists = UnitOnWallHistory::where('unit_on_wall_id', $unit->id)
                ->where('action', $action)
                ->where('job_schedule_id', $job->id)
                ->exists();

            if ($exists) {
                return;
            }

            UnitOnWallHistory::create([
                'unit_on_wall_id' => $unit->id,
                'action' => $action,
                'customer_id' => $unit->customer_id,
                'customer_name' => $unit->company_name,
                'location' => $unit->room_name,
                'action_date' => $actionDate ?: ($job->completed_at ? \Carbon\Carbon::parse($job->completed_at)->toDateString() : now()->toDateString()),
                'technician_id' => $job->assigned_technician_id,
                'technician_name' => $job->assignedTechnician?->name,
                'job_schedule_id' => $job->id,
                'job_schedule_number' => $job->job_number,
                'notes' => $notes,
                'created_by' => \Auth::id(),
            ]);
        } catch (\Throwable $e) {
            \Log::warning("Riwayat Unit On Wall ({$action}) gagal dicatat untuk unit {$unit->id}, job {$job->job_number}: ".$e->getMessage());
        }
    }

    private function autoUpdateUnitOnWallLastServiceDate(JobSchedule $serviceJob, $jobAdvice)
    {
        try {
            
            if (!$jobAdvice || !$serviceJob->building_id) {
                \Log::warning("Missing required data for Service Job {$serviceJob->job_number}. Building ID: {$serviceJob->building_id}, JobAdvice ID: " . ($jobAdvice->id ?? 'N/A'));
                return;
            }
            
            // Get service date (use completed_at if available, otherwise use schedule_date)
            $serviceDate = $serviceJob->completed_at 
                ? \Carbon\Carbon::parse($serviceJob->completed_at)->toDateString()
                : ($serviceJob->schedule_date 
                    ? $serviceJob->schedule_date->toDateString() 
                    : null);
            
            if (!$serviceDate) {
                \Log::warning("No service date found for Service Job {$serviceJob->job_number}. Skipping last_service_date update.");
                return;
            }
            
            $serviceRooms = collect();
            if ($serviceJob->room_id) {
                $serviceRooms->push([
                    'room_id' => $serviceJob->room_id,
                    'room_name' => $serviceJob->room_name,
                ]);
            }

            if ($serviceRooms->isEmpty()) {
                $serviceJob->loadMissing('jobScheduleRooms');
                $serviceRooms = $serviceJob->jobScheduleRooms
                    ->map(fn ($room) => [
                        'room_id' => $room->room_id,
                        'room_name' => $room->room_name,
                    ])
                    ->filter(fn ($room) => !empty($room['room_id']) || !empty($room['room_name']))
                    ->values();
            }

            if ($serviceRooms->isEmpty()) {
                \Log::warning("Missing room data for Service Job {$serviceJob->job_number}. Cannot update Unit On Wall last_service_date safely.");
                return;
            }

            // Find UnitOnWall records that match this service job.
            // Multi-room jobs often store room data in job_schedule_rooms, not job_schedules.room_id.
            $units = \App\Models\UnitOnWall::where('customer_id', $jobAdvice->customer_id)
                ->where('building_id', $serviceJob->building_id)
                ->whereIn('status', ['active', 'installed', 'on_wall', 'on wall', 'onwall'])
                ->where(function ($query) use ($serviceRooms) {
                    foreach ($serviceRooms as $room) {
                        $query->orWhere(function ($roomQuery) use ($room) {
                            if (!empty($room['room_id'])) {
                                $roomQuery->where('room_id', $room['room_id']);
                            }

                            if (!empty($room['room_name'])) {
                                $roomQuery->orWhereRaw('LOWER(TRIM(room_name)) = ?', [strtolower(trim($room['room_name']))]);
                            }
                        });
                    }
                })
                // QA 27 Nov 2026 (ADS-CSR/26-11/0001, BLP-CSR/26-11/0005): CSR kontrak
                // BLP-CA/26-11/0006 mencatat "Service by job ..." dan last_service_date ke unit
                // kontrak BLP-CA/26-11/0004 dan unit trial SQ lain di ruangan yang sama. Hanya
                // unit kontrak ini (rantai renewal/switching; data lama tanpa kontrak tetap ikut).
                ->when($jobAdvice->contract_id ?? null, fn ($query, $contractId) => $query->scopedToContracts(Contract::renewalLineageIds($contractId)))
                ->get();
            
            if ($units->isEmpty()) {
                return;
            }
            
            $unitsUpdated = 0;
            
            // Update last_service_date for each unit
            foreach ($units as $unit) {
                // Only update if service date is newer than current last_service_date
                if (!$unit->last_service_date || $serviceDate > $unit->last_service_date->toDateString()) {
                    $unit->update([
                        'last_service_date' => $serviceDate,
                        'updated_by' => \App\Models\User::first()?->id ?? null
                    ]);
                    
                    $unitsUpdated++;
                } else {
                }

                // QA 25 Nov 2026: tab Service Unit On Wall kosong karena service tidak pernah
                // dicatat di riwayat. Sekali per unit per job.
                $this->recordUnitOnWallHistory($unit, 'service', $serviceJob, "Service by job {$serviceJob->job_number}.", $serviceDate);
            }
            
            if ($unitsUpdated > 0) {
            }
            
            return $unitsUpdated;
            
        } catch (\Exception $e) {
            \Log::error("Failed to auto-update last_service_date for Service Job {$serviceJob->job_number}: " . $e->getMessage());
            // Don't throw - non-critical error
        }
    }

    private function ensureFirstServiceAfterCancelledRemoveFree(JobSchedule $removeJob): int
    {
        try {
            $removeJob->loadMissing([
                'jobAdvice.quotation',
                'jobScheduleRooms.rentals.jobAdviceRoom',
            ]);

            $quotationNumber = $removeJob->quotation_number
                ?: $removeJob->jobAdvice?->quotation?->quotation_number;

            $roomIds = $removeJob->jobScheduleRooms
                ->pluck('room_id')
                ->push($removeJob->room_id)
                ->filter()
                ->unique()
                ->values();

            if (!$quotationNumber || $roomIds->isEmpty()) {
                \Log::warning('Cannot auto-create CSR after Remove Free cancellation: missing quotation number or room scope.', [
                    'job_schedule_id' => $removeJob->id,
                    'job_number' => $removeJob->job_number,
                    'quotation_number' => $quotationNumber,
                    'room_ids' => $roomIds->all(),
                ]);

                return 0;
            }

            $contract = \App\Models\Contract::with([
                    'quotation',
                    'contractRooms.room.building',
                ])
                ->whereHas('quotation', function ($query) use ($quotationNumber) {
                    $query->where('quotation_number', $quotationNumber);
                })
                ->latest('id')
                ->first();

            if (!$contract) {
                return 0;
            }

            $jobAdvices = \App\Models\JobAdvice::with([
                    'contract.quotation',
                    'rooms.contractRoom.room.building',
                    'rooms.rentalProduct.serviceFrequency',
                ])
                ->where('contract_id', $contract->id)
                ->where('status', 'approved')
                ->whereIn(DB::raw('LOWER(type)'), ['install', 'service'])
                ->orderBy('id')
                ->get();

            $createdCount = 0;

            foreach ($jobAdvices as $jobAdvice) {
                $roomsByPhysicalRoom = $jobAdvice->rooms
                    ->filter(function ($jaRoom) use ($roomIds, $jobAdvice) {
                        $roomId = $jaRoom->contractRoom?->room_id;

                        if (!$roomId || !$roomIds->contains($roomId)) {
                            return false;
                        }

                        return \App\Models\UnitOnWall::where('customer_id', $jobAdvice->customer_id)
                            ->where('room_id', $roomId)
                            ->whereIn('status', $this->activeUnitOnWallStatusesForScheduling())
                            ->whereNotNull('serial_number_id')
                            ->exists();
                    })
                    ->groupBy(function ($jaRoom) {
                        return $jaRoom->contract_room_id
                            ? 'contract-room:' . $jaRoom->contract_room_id
                            : 'room:' . ($jaRoom->contractRoom?->room_id ?? $jaRoom->room_name);
                    });

                foreach ($roomsByPhysicalRoom as $roomGroup) {
                    $jaRoomIds = $roomGroup->pluck('id')->all();

                    if ($this->activeServiceScheduleExistsForJobAdviceRooms($jobAdvice->id, $jaRoomIds)) {
                        continue;
                    }

                    DB::transaction(function () use ($jobAdvice, $roomGroup, &$createdCount) {
                        // Unit-only rentals never get a CSR/service job — they follow the
                        // independent install -> check chain. Scope this auto-created CSR to
                        // refill-bearing rentals only, otherwise a mixed physical room (unit_only
                        // + unit_refill/refill_only) incorrectly pulls the unit_only rental into
                        // the refill's service chain (see RepairMixedRentalFollowUpSchedules).
                        $serviceEligibleRoomGroup = $roomGroup->filter(function ($item) {
                            $rentalType = strtolower((string) ($item->rentalProduct?->rental_type ?? 'unit_refill'));
                            return $rentalType !== 'unit_only';
                        })->values();

                        if ($serviceEligibleRoomGroup->isEmpty()) {
                            return;
                        }

                        $primaryRoom = $serviceEligibleRoomGroup->first();
                        $contractRoom = $primaryRoom->contractRoom;
                        $room = $contractRoom?->room;
                        $building = $room?->building;
                        $roomId = $contractRoom?->room_id;
                        $rental = $primaryRoom->rentalProduct;
                        $serviceFrequencyObj = $rental?->serviceFrequency;
                        $serviceFrequency = $serviceFrequencyObj?->frequency_times_per_month
                            ?? $serviceFrequencyObj?->frequency_months
                            ?? null;

                        $schedule = JobSchedule::create([
                            'job_number' => null,
                            'type' => 'service_first',
                            'status' => 'scheduled',
                            'job_advice_id' => $jobAdvice->id,
                            'building_id' => $building?->id,
                            'building_name' => $building?->building_name,
                            'room_id' => $roomId,
                            'room_name' => $primaryRoom->room_name,
                            'company_name' => $jobAdvice->company_name,
                            'contract_number' => $jobAdvice->contract?->contract_number,
                            'quotation_number' => $jobAdvice->contract?->quotation?->quotation_number,
                            'schedule_date' => $jobAdvice->first_service_date ?? $jobAdvice->expected_date,
                            'expected_date' => $jobAdvice->first_service_date ?? $jobAdvice->expected_date,
                            'period' => 1,
                            'service_frequency' => $serviceFrequency,
                            'service_period_type' => $serviceFrequencyObj?->name ?? 'monthly',
                            'reference_number' => $jobAdvice->job_advice_number,
                            'internal_notes' => "Auto-generated first CSR because related Remove Free was cancelled while Unit On Wall remains installed. JA: {$jobAdvice->job_advice_number}",
                            'material_checked' => false,
                            'material_checked_at' => null,
                            'created_by' => Auth::id(),
                            'updated_by' => Auth::id(),
                        ]);

                        $jobScheduleRoom = \App\Models\JobScheduleRoom::create([
                            'job_schedule_id' => $schedule->id,
                            'job_advice_room_id' => $primaryRoom->id,
                            'room_name' => $primaryRoom->room_name,
                            'room_id' => $roomId,
                            'status' => \App\Models\JobScheduleRoom::STATUS_PENDING,
                            'material_return_status' => \App\Models\JobScheduleRoom::MATERIAL_RETURN_NOT_REQUIRED,
                            'notes' => 'Auto-generated first CSR after Remove Free cancellation.',
                            'created_by' => Auth::id(),
                            'updated_by' => Auth::id(),
                        ]);

                        $isPrimary = true;
                        foreach ($serviceEligibleRoomGroup as $rentalItem) {
                            \App\Models\JobScheduleRoomRental::create([
                                'job_schedule_room_id' => $jobScheduleRoom->id,
                                'job_advice_room_id' => $rentalItem->id,
                                'is_primary' => $isPrimary,
                            ]);

                            $rentalItem->update([
                                'service_job_schedule_id' => $schedule->id,
                                'rental_has_service' => true,
                                'unit_already_installed' => true,
                                'updated_by' => Auth::id(),
                            ]);

                            $isPrimary = false;
                        }

                        $createdCount++;
                    });
                }
            }

            return $createdCount;
        } catch (\Exception $e) {
            \Log::error("Failed to auto-create CSR after cancelling Remove Free {$removeJob->job_number}: " . $e->getMessage());

            return 0;
        }
    }

    private function activeServiceScheduleExistsForJobAdviceRooms(int $jobAdviceId, array $jobAdviceRoomIds): bool
    {
        return JobSchedule::where('job_advice_id', $jobAdviceId)
            ->whereIn('type', ['service', 'service_first', 'service_routine'])
            ->whereNotIn('status', ['cancelled', 'undone'])
            ->where(function ($query) use ($jobAdviceRoomIds) {
                $query->whereHas('jobScheduleRooms', function ($roomQuery) use ($jobAdviceRoomIds) {
                    $roomQuery->whereIn('job_advice_room_id', $jobAdviceRoomIds);
                })->orWhereHas('jobScheduleRooms.rentals', function ($rentalQuery) use ($jobAdviceRoomIds) {
                    $rentalQuery->whereIn('job_advice_room_id', $jobAdviceRoomIds);
                });
            })
            ->exists();
    }

    private function resolveRenewalSourceContractForJobAdvice($jobAdvice): ?Contract
    {
        if (!$jobAdvice) {
            return null;
        }

        $jobAdvice->loadMissing('contract.quotation');

        $contract = $jobAdvice->contract;
        $quotation = $contract?->quotation;

        if (
            !$contract
            || !$quotation
            || $quotation->quotation_type !== 'renewal'
            || !$quotation->existing_contract_id
        ) {
            return null;
        }

        $sourceContract = Contract::findRenewalSource($quotation->existing_contract_id);

        return $sourceContract && (int) $sourceContract->id !== (int) $contract->id
            ? $sourceContract
            : null;
    }

    private function getInstalledSerialNumberIdsForRemoveJob(JobSchedule $removeJob, $jobAdvice, ?Contract $renewalSourceContract = null): array
    {
        if (!$jobAdvice) {
            return [];
        }

        $installedIds = $this->serialNumberIdsInstalledByInstallJobs($removeJob, $jobAdvice, $renewalSourceContract);
        if (empty($installedIds)) {
            return [];
        }

        // Topan 15 Des 2026 (MARS-RV/26-12/0003, SN a7): unit yang masuk lewat Ganti Unit tidak
        // pernah lewat job Install, jadi dulu hilang dari daftar Remove dan tidak ikut dilepas.
        // Unit On Wall aktif milik kontrak job ini (rantai renewal) ikut dihitung.
        $contractIds = $this->removeJobContractIds($jobAdvice, $renewalSourceContract);
        $onWallIds = empty($contractIds) ? [] : \App\Models\UnitOnWall::whereIn('contract_id', $contractIds)
            ->whereIn('status', ['active', 'installed', 'on_wall', 'on wall', 'onwall'])
            ->whereNotNull('serial_number_id')
            ->pluck('serial_number_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return array_values(array_unique(array_merge($installedIds, $onWallIds)));
    }

    private function serialNumberIdsInstalledByInstallJobs(JobSchedule $removeJob, $jobAdvice, ?Contract $renewalSourceContract = null): array
    {
        try {
            $jobAdviceIds = collect([$jobAdvice->id]);

            if ($renewalSourceContract) {
                $sourceJobAdviceIds = \App\Models\JobAdvice::where('contract_id', $renewalSourceContract->id)
                    ->pluck('id');

                $jobAdviceIds = $sourceJobAdviceIds->merge($jobAdviceIds);
            }

            $jobAdviceIds = $jobAdviceIds
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();

            if ($jobAdviceIds->isEmpty()) {
                return [];
            }

            $installJobIds = \App\Models\JobSchedule::whereIn('job_advice_id', $jobAdviceIds->all())
                ->whereIn(DB::raw('LOWER(type)'), ['install', 'install_free'])
                ->whereIn(DB::raw('LOWER(status)'), ['completed', 'done_job', 'done job'])
                ->orderBy('id')
                ->pluck('id');

            if ($installJobIds->isEmpty()) {
                return [];
            }

            $materialIssueNumbers = \App\Models\MaterialIssue::whereHas('jobAssignMaterialIssues.jobAssignSchedule', function ($query) use ($installJobIds) {
                    $query->whereIn('job_schedule_id', $installJobIds->all());
                })
                ->pluck('issue_number')
                ->filter()
                ->unique()
                ->values();

            if ($materialIssueNumbers->isEmpty()) {
                return [];
            }

            return $this->getSerialNumberIdsFromInventoryIssuingReferences($materialIssueNumbers->all());
        } catch (\Exception $e) {
            \Log::error("Failed to fetch installed SNs for Remove Job {$removeJob->job_number}: " . $e->getMessage());
            return [];
        }
    }

    /**
     * The contracts a Remove job is allowed to take units off the wall for: its own, plus
     * the source contract when this Remove belongs to a renewal.
     */
    private function removeJobContractIds($jobAdvice, ?Contract $renewalSourceContract = null): array
    {
        // Seluruh rantai renewal, bukan hanya satu langkah ke belakang: unit tetap membawa
        // contract_id kontrak yang memasangnya.
        return collect(Contract::renewalLineageIds($jobAdvice?->contract_id))
            ->push($renewalSourceContract?->id)
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Narrow a Unit On Wall query to the Remove job's own contract(s).
     *
     * The rule and the reason it probes first live on the model, so the Lost Unit Report
     * retirement path applies exactly the same scoping - see UnitOnWall::scopeScopedToContracts().
     */
    private function scopeUnitOnWallsToContracts($query, array $contractIds): void
    {
        $query->scopedToContracts($contractIds);
    }

    private function getSerialNumberIdsFromInventoryIssuingReferences(array $referenceNumbers): array
    {
        if (empty($referenceNumbers)) {
            return [];
        }

        $serialNumberIds = DB::table('inventory_issuing_items')
            ->join('inventory_issuings', 'inventory_issuing_items.inventory_issuing_id', '=', 'inventory_issuings.id')
            ->whereIn('inventory_issuings.reference_no', $referenceNumbers)
            ->whereNotNull('inventory_issuing_items.serial_number_id')
            ->pluck('inventory_issuing_items.serial_number_id');

        if (\Illuminate\Support\Facades\Schema::hasTable('inventory_issuing_item_serials')) {
            $linkedSerialNumberIds = DB::table('inventory_issuing_item_serials')
                ->join('inventory_issuing_items', 'inventory_issuing_item_serials.inventory_issuing_item_id', '=', 'inventory_issuing_items.id')
                ->join('inventory_issuings', 'inventory_issuing_items.inventory_issuing_id', '=', 'inventory_issuings.id')
                ->whereIn('inventory_issuings.reference_no', $referenceNumbers)
                ->whereNotNull('inventory_issuing_item_serials.serial_number_id')
                ->pluck('inventory_issuing_item_serials.serial_number_id');

            $serialNumberIds = $serialNumberIds->merge($linkedSerialNumberIds);
        }

        return $serialNumberIds
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    private function activeUnitOnWallStatusesForScheduling(): array
    {
        return ['active', 'installed', 'on_wall', 'on wall', 'onwall'];
    }

    private function isRemoveJobType(?string $type): bool
    {
        return in_array(strtolower(trim((string) $type)), ['remove', 'remove_free', 'remove free', 'removal', 'rv', 'rf'], true);
    }

    /**
     * MOM6: Auto-cancel remove job if customer continues to contract
     * 
     * "nah jika unit remove tapi sudah lanjut ke contract, maka job untuk removenya tercancel secara otomatis.
     *  statusnya jadi canceled. dan ini system yang membuatnya."
     * 
     * This method should be called from ContractController when a contract is created from trial
     */
    public static function autoCancelRemoveJobForContract($jobAdviceId, $reason = null)
    {
        try {
            // Find all pending remove jobs for this job advice
            $removeJobs = JobSchedule::where('job_advice_id', $jobAdviceId)
                ->where('type', 'remove')
                ->whereIn('status', ['scheduled', 'pending'])
                ->get();
            
            if ($removeJobs->isEmpty()) {
                \Log::info("No pending remove jobs found for Job Advice ID {$jobAdviceId}");
                return 0;
            }
            
            $cancelledCount = 0;
            
            foreach ($removeJobs as $removeJob) {
                $removeJob->update([
                    'status' => 'cancelled',
                    'internal_notes' => ($removeJob->internal_notes ?? '') . "\n\n[SYSTEM AUTO-CANCELLED at " . now()->format('Y-m-d H:i:s') . "] " . 
                                       ($reason ?? 'Customer continued to contract. Unit will remain at location.'),
                    'updated_by' => \App\Models\User::first()?->id ?? null // Use first user or null
                ]);
                
                $cancelledCount++;
                
                \Log::info("Auto-cancelled remove job {$removeJob->job_number} - Customer continued to contract");
            }
            
            return $cancelledCount;
            
        } catch (\Exception $e) {
            \Log::error("Failed to auto-cancel remove jobs for JA ID {$jobAdviceId}: " . $e->getMessage());
            return 0;
        }
    }

    /**
     * Suspend job (Job diselesaikan tapi TIDAK ditagih)
     * Requirement: job-operational.md line 16
     */
    public function suspend(Request $request, JobSchedule $jobSchedule)
    {
        $validator = Validator::make($request->all(), [
            'notes' => 'nullable|string|max:500'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            $jobSchedule->suspend();
            
            if ($request->has('notes')) {
                $jobSchedule->update([
                    'internal_notes' => ($jobSchedule->internal_notes ?? '') . "\n[SUSPEND] " . $request->notes,
                    'updated_by' => Auth::id()
                ]);
            }

            return response()->json([
                'status' => 'success',
                'message' => 'Job suspended successfully (will NOT be invoiced)',
                'data' => $jobSchedule->fresh()
            ]);
        } catch (\RuntimeException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage()
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Error suspending job: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Mark job as DPF (Done but Force-charged - Job diselesaikan tapi TETAP ditagih)
     * Requirement: job-operational.md line 16
     */
    public function markAsDpf(Request $request, JobSchedule $jobSchedule)
    {
        $validator = Validator::make($request->all(), [
            'notes' => 'nullable|string|max:500'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            $jobSchedule->markAsDpf();
            
            if ($request->has('notes')) {
                $jobSchedule->update([
                    'internal_notes' => ($jobSchedule->internal_notes ?? '') . "\n[DPF] " . $request->notes,
                    'updated_by' => Auth::id()
                ]);
            }

            return response()->json([
                'status' => 'success',
                'message' => 'Job marked as DPF successfully (will be invoiced)',
                'data' => $jobSchedule->fresh()
            ]);
        } catch (\RuntimeException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage()
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Error marking job as DPF: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * MOM13: Create first service job together with install job
     * "service pertama itu di buat bersama dengan install"
     */
    private function createFirstServiceWithInstall(JobSchedule $installJob, $jobAdvice, $request)
    {
        try {
            // Check if first service already exists
            $existingFirstService = JobSchedule::where('job_advice_id', $jobAdvice->id)
                ->where('type', 'service')
                ->where('period', 1)
                ->first();
            
            if ($existingFirstService) {
                \Log::info("First service already exists for Job Advice {$jobAdvice->job_advice_number}. Skipping.");
                return null;
            }
            
            // Load rental product to get service frequency
            $jobAdvice->load(['rooms.rentalProduct.serviceFrequency', 'contract']);
            $installJob->loadMissing('jobScheduleRooms');
            $eligibleRoomIds = $installJob->jobScheduleRooms
                ->where('status', \App\Models\JobScheduleRoom::STATUS_COMPLETED)
                ->pluck('room_id')
                ->filter()
                ->unique()
                ->values()
                ->all();

            if (empty($eligibleRoomIds)) {
                \Log::warning("No completed install rooms found for {$installJob->job_number}. Skipping first service generation.");
                return;
            }
            
            // Get service frequency from rental
            $serviceFrequency = null;
            $servicePeriodType = 'monthly';
            $frequencyMonths = 1;
            $frequencyTimes = 1;
            
            if ($jobAdvice->rooms && $jobAdvice->rooms->isNotEmpty()) {
                $firstRoom = $jobAdvice->rooms->first();
                if ($firstRoom->rentalProduct && $firstRoom->rentalProduct->serviceFrequency) {
                    $sf = $firstRoom->rentalProduct->serviceFrequency;
                    $serviceFrequency = $sf->frequency_times_per_month ?? 1;
                    $frequencyMonths = $sf->frequency_months ?? 1;
                    $frequencyTimes = $sf->frequency_times_per_month ?? 1;
                    
                    if ($frequencyMonths == 1) $servicePeriodType = 'monthly';
                    elseif ($frequencyMonths == 2) $servicePeriodType = 'bi_monthly';
                    elseif ($frequencyMonths == 3) $servicePeriodType = 'quarterly';
                    elseif ($frequencyMonths == 6) $servicePeriodType = 'semi_annually';
                    elseif ($frequencyMonths >= 12) $servicePeriodType = 'annually';
                }
            }
            
            // Calculate first service date
            $installDate = $request->schedule_date ?? now();
            $baseInstallDate = \Carbon\Carbon::parse($installDate);
            
            if ($frequencyTimes > 1) {
                // High Frequency (e.g. 1 Month 4x) - Interval in Days
                // Formula: (30 days * frequency_months) / frequency_times
                $daysInPeriod = 30 * $frequencyMonths;
                $intervalDays = floor($daysInPeriod / $frequencyTimes);
                // First service is 1 interval after install
                $firstServiceDate = $baseInstallDate->copy()->addDays($intervalDays);
            } else {
                // Standard Frequency (e.g. Monthly) - Interval in Months
                $firstServiceDate = $baseInstallDate->copy()->addMonths($frequencyMonths);
            }
            
            // MOM14 Fix: New Job should not have a Job Number until assigning team
            $jobNumber = null;
            
            // Build room list
            $roomNames = $jobAdvice->rooms
                ->filter(fn ($jaRoom) => in_array((int) $this->getJobAdviceRoomPhysicalRoomId($jaRoom), array_map('intval', $eligibleRoomIds), true))
                ->pluck('room_name')
                ->filter()
                ->toArray();
            $roomListNote = count($roomNames) > 0 
                ? "\n[Rooms: " . implode(', ', $roomNames) . "]"
                : '';
            
            // Create first service schedule
            $firstService = JobSchedule::create([
                'job_number' => $jobNumber,
                'type' => 'service',
                'status' => 'scheduled',
                'job_advice_id' => $jobAdvice->id,
                'building_id' => $installJob->building_id,
                'company_name' => $installJob->company_name,
                'contract_number' => $installJob->contract_number,
                'quotation_number' => $installJob->quotation_number,
                'room_id' => null,
                'schedule_date' => $firstServiceDate,
                'expected_date' => $firstServiceDate,
                'period' => 1,
                'service_frequency' => $serviceFrequency,
                'service_period_type' => $servicePeriodType,
                'internal_notes' => "First service (created with install job {$installJob->job_number}){$roomListNote}",
                'created_by' => Auth::id(),
                'updated_by' => Auth::id()
            ]);
            
            $this->syncJobScheduleRoomsFromJobAdvice($firstService, $jobAdvice, 'service_job_schedule_id');
            
            \Log::info("MOM13: Created first service {$firstService->job_number} together with install {$installJob->job_number}");
            
            return $firstService;
            
        } catch (\Exception $e) {
            \Log::error("Failed to create first service with install: " . $e->getMessage());
            return null;
        }
    }
    
    /**
     * Generate the follow-up service/check periods after the FIRST service/check job completes.
     *
     * Refill-only flows fan out into additional service periods, while unit-only flows fan out
     * into check periods. Standalone Service Job Advices create their first job as service_routine
     * (and may leave the period unset), so service_routine must be treated as a possible first
     * period alongside service/service_first.
     */
    private function generateFollowUpServiceSchedules(JobSchedule $completedFirstService, $jobAdvice): void
    {
        if (!$jobAdvice) {
            return;
        }

        $type = strtolower(trim((string) $completedFirstService->type));
        if (!in_array($type, ['service', 'service_first', 'service_routine'], true)) {
            return;
        }

        // Only the first period fans out the remaining periods. Standalone Service JAs may store
        // the first job with a null/empty period, so treat that as the first period as well.
        $period = $completedFirstService->period;
        if ($period !== null && $period !== '' && (int) $period !== 1) {
            return;
        }

        if ($this->completedScheduleIsUnitOnlyFlow($completedFirstService, $jobAdvice)) {
            $this->generateUnitOnlyCheckSchedulesAfterInstall($completedFirstService, $jobAdvice);
        } else {
            $this->generateAllRemainingServices($completedFirstService, $jobAdvice);
        }
    }

    /**
     * Determine whether a completed service/check schedule belongs to a unit-only rental flow,
     * so its follow-up periods should be generated as checks rather than refill services.
     */
    private function completedScheduleIsUnitOnlyFlow(JobSchedule $schedule, $jobAdvice): bool
    {
        $schedule->loadMissing('jobScheduleRooms.rentals');

        $jaRoomIds = $schedule->jobScheduleRooms
            ->flatMap(fn ($room) => $room->rentals->pluck('job_advice_room_id'))
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (empty($jaRoomIds)) {
            $jaRoomIds = $schedule->jobScheduleRooms
                ->pluck('job_advice_room_id')
                ->filter()
                ->unique()
                ->values()
                ->all();
        }

        if (empty($jaRoomIds)) {
            return false;
        }

        $jobAdvice->loadMissing('rooms.rentalProduct');
        $relevantRooms = $jobAdvice->rooms->whereIn('id', $jaRoomIds);

        if ($relevantRooms->isEmpty()) {
            return false;
        }

        return $relevantRooms->every(fn ($jaRoom) => $this->jobAdviceRoomShouldGenerateUnitOnlyCheck($jaRoom));
    }

    private function getServiceEligibleJobAdviceRoomsForSchedule(JobSchedule $schedule, $jobAdvice, array $eligibleRoomIds): \Illuminate\Support\Collection
    {
        $eligibleRoomIds = array_map('intval', $eligibleRoomIds);

        $schedule->loadMissing('jobScheduleRooms.rentals.jobAdviceRoom');
        $linkedJaRoomIds = $schedule->jobScheduleRooms
            ->flatMap(fn ($room) => $room->rentals->pluck('job_advice_room_id'))
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($linkedJaRoomIds->isEmpty()) {
            $linkedJaRoomIds = $schedule->jobScheduleRooms
                ->pluck('job_advice_room_id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();
        }

        $jobAdvice->loadMissing('rooms.rentalProduct.serviceFrequency');

        $serviceEligibleRooms = $jobAdvice->rooms
            ->filter(function ($jaRoom) use ($eligibleRoomIds, $linkedJaRoomIds) {
                $physicalRoomId = $this->getJobAdviceRoomPhysicalRoomId($jaRoom);

                if (!$physicalRoomId || !in_array((int) $physicalRoomId, $eligibleRoomIds, true)) {
                    return false;
                }

                return !$this->jobAdviceRoomShouldGenerateUnitOnlyCheck($jaRoom);
            })
            ->values();

        if ($linkedJaRoomIds->isEmpty()) {
            return $serviceEligibleRooms;
        }

        $linkedServiceRooms = $serviceEligibleRooms
            ->filter(fn ($jaRoom) => $linkedJaRoomIds->contains((int) $jaRoom->id))
            ->values();

        // Historical mixed-rental jobs may have their first CSR incorrectly linked only to the
        // Unit Only rental. Fall back to service-eligible rentals in the same finalized physical
        // room so missing CSR periods can still be generated without widening a valid CSR scope.
        return $linkedServiceRooms->isNotEmpty() ? $linkedServiceRooms : $serviceEligibleRooms;
    }

    private function jobScheduleRepresentsUnitOnlyCheck(JobSchedule $job): bool
    {
        $type = strtolower(trim((string) $job->type));
        if (!in_array($type, ['service', 'service_first', 'service_routine'], true)) {
            return false;
        }

        $jobAdvice = $job->jobAdvice;
        if (!$jobAdvice) {
            return false;
        }

        return $this->completedScheduleIsUnitOnlyFlow($job, $jobAdvice);
    }

    private function jobScheduleSkipsMaterialAssignment(JobSchedule $job): bool
    {
        $type = strtolower(trim((string) $job->type));

        return in_array($type, ['remove', 'remove_free', 'remove free', 'removal', 'check'], true)
            || $job->skipsMaterialByJobAdviceDeclaration()
            || $this->jobScheduleRepresentsUnitOnlyCheck($job);
    }

    private function documentTypeForJobSchedule(JobSchedule $job): string
    {
        $type = strtolower(trim((string) $job->type));
        $jaType = strtolower(trim((string) ($job->jobAdvice?->type ?? '')));

        if ($type === 'install' || $type === 'install_free') {
            return ($jaType === 'install_free' || $type === 'install_free') ? 'installation_free' : 'installation_report';
        }

        if (in_array($type, ['service', 'service_first', 'service_routine'], true)) {
            return $this->jobScheduleRepresentsUnitOnlyCheck($job)
                ? 'installation_report'
                : 'customer_service_report';
        }

        if (str_contains($type, 'remove')) {
            return ($type === 'remove_free' || $type === 'remove free' || $jaType === 'remove_free') ? 'remove_free' : 'remove';
        }

        if (in_array($type, ['change', 'change unit'], true) && in_array($jaType, ['change_rental', 'change rental'], true)) {
            return 'job_schedule_change_rental'; // CHR (Tim 30 Nov 2026)
        }

        if (in_array($type, ['extra', 'change', 'change unit'], true)) {
            return 'job_schedule_extra'; // EXT
        }

        if ($type === 'complain') {
            return 'job_schedule_complain'; // NR
        }

        return 'job_schedule';
    }

    /**
     * MOM13: Generate ALL remaining services when first service completes
     * "setelah service pertama selesai dia akan generate sisa 11 service nya"
     */
    public function generateAllRemainingServices(JobSchedule $completedFirstService, $jobAdvice)
    {
        // Concurrent/duplicate completion requests (double-submit, retried network call) can
        // otherwise both pass the "does period N already exist?" checks below before either
        // INSERT commits, creating duplicate JobSchedule rows for the same period. Serialize
        // per job_advice so only one run executes generation at a time.
        $lock = Cache::lock("generate-remaining-services:{$jobAdvice->id}", 30);

        if (!$lock->get()) {
            \Log::info("generateAllRemainingServices already running for JA {$jobAdvice->id}. Skipping concurrent call.");
            return;
        }

        try {
            // Only run for the first service. Standalone Service JAs may leave the first period
            // unset, so treat a null/empty period as the first period too.
            if ($completedFirstService->period !== null && $completedFirstService->period !== '' && (int) $completedFirstService->period !== 1) {
                \Log::info("Not first service (period {$completedFirstService->period}). Skipping bulk service generation.");
                return;
            }

            $eligibleRoomIds = $this->getFinalizedRoomIdsForSchedule($completedFirstService);

            if (empty($eligibleRoomIds)) {
                \Log::warning("No completed rooms found for first service {$completedFirstService->job_number}. Skipping remaining service generation.");
                return;
            }

            $serviceEligibleRooms = $this->getServiceEligibleJobAdviceRoomsForSchedule($completedFirstService, $jobAdvice, $eligibleRoomIds);
            if ($serviceEligibleRooms->isEmpty()) {
                \Log::info("No refill/service rental rows found for first service {$completedFirstService->job_number}. Skipping remaining CSR services.");
                return;
            }

            // QA batch 4 (27 Nov 2026, JA ADS-JA/26-11/0007 Ruang-5): satu ruangan bisa memegang
            // beberapa rental dengan frekuensi service berbeda (TestRO2b1x 2 bulan 1x + TestVG1b1x
            // 1 bulan 1x). Dulu hanya rental PERTAMA yang dibaca, jadi seluruh ruangan ikut ritme
            // 2-bulanan (5 baris) dan 11 service bulanan TestVG1b1x tidak pernah dibuat. Sekarang
            // tiap frekuensi mendapat seri job sendiri (period 2..N per seri), hanya menautkan
            // rental miliknya. Rental berfrekuensi sama tetap satu seri seperti sebelumnya.
            $serviceSeries = $this->groupServiceRoomsIntoFrequencySeries($serviceEligibleRooms);
            $existingBySeries = $this->existingServicePeriodsBySeries($jobAdvice, $serviceSeries);
            $storeSeriesInterval = \Illuminate\Support\Facades\Schema::hasColumn((new JobSchedule)->getTable(), 'service_interval_days');
            $planned = [];

            foreach ($serviceSeries as $seriesIndex => $series) {
                $plan = $this->planServiceFrequencySeries(
                    $completedFirstService,
                    $jobAdvice,
                    $serviceSeries,
                    $seriesIndex,
                    $existingBySeries[$seriesIndex] ?? ['periods' => [], 'conflicts' => []]
                );
                $serviceRental = $plan['rental'];

                if ($plan['skip'] === 'no_total') {
                    // Penyebab paling sering bukan "kontraknya memang cuma 1 periode",
                    // melainkan rental tanpa service frequency — dan itu menghasilkan 0
                    // tanpa keterangan apa pun. Sebutkan penyebabnya supaya tidak terbaca
                    // sebagai "tidak ada yang perlu dibuat".
                    $reason = match (true) {
                        ! $serviceRental => 'rental tidak terbaca dari ruangan yang selesai',
                        ! $serviceRental->serviceFrequency => "master rental '{$serviceRental->rental_name}' (id {$serviceRental->id}) belum punya service frequency",
                        ! $jobAdvice->contract?->start_date || ! $jobAdvice->contract?->end_date => 'kontraknya belum punya tanggal mulai/selesai',
                        default => 'periode kontrak hanya cukup untuk satu kali service',
                    };

                    \Log::warning(
                        "Tidak ada service lanjutan yang dibuat untuk {$completedFirstService->job_number}: {$reason}.",
                        [
                            'job_schedule_id' => $completedFirstService->id,
                            'job_advice_id' => $jobAdvice->id,
                            'master_rental_id' => $serviceRental?->id,
                            'service_frequency_id' => $serviceRental?->service_frequency_id,
                            'total_services' => $plan['total'],
                        ]
                    );

                    continue;
                }

                if ($plan['skip'] === 'conflict') {
                    // Job lama (dibuat sebelum perbaikan ini) masih menautkan rental seri ini ke
                    // seri rental lain. Membuat seri baru di sini akan menjadwalkan rental yang
                    // sama dua kali — rapikan dulu lewat operational:repair-multi-frequency-room-services.
                    \Log::warning(
                        "Seri service rental '{$serviceRental?->rental_name}' untuk {$completedFirstService->job_number} dilewati: job lama masih menautkannya ke seri rental lain.",
                        [
                            'job_schedule_id' => $completedFirstService->id,
                            'job_advice_id' => $jobAdvice->id,
                            'job_advice_room_ids' => $plan['ja_room_ids'],
                            'conflicting_job_schedule_ids' => $plan['conflicts'],
                        ]
                    );

                    continue;
                }

                array_push($planned, ...$plan['rows']);
            }

            // Buat baris berurutan menurut tanggal (lalu seri), supaya service beberapa rental di
            // bulan yang sama berdampingan dan bukan seri demi seri.
            usort($planned, fn ($a, $b) => [$a['date']->format('Y-m-d'), $a['series_index'], $a['period']]
                <=> [$b['date']->format('Y-m-d'), $b['series_index'], $b['period']]);

            $servicesCreated = [];

            foreach ($planned as $plan) {
                // MOM14 Fix: New Job should not have a Job Number until assigning team
                $attributes = [
                    'job_number' => null,
                    'type' => 'service',
                    'status' => 'scheduled',
                    'job_advice_id' => $jobAdvice->id,
                    'building_id' => $completedFirstService->building_id,
                    'company_name' => $completedFirstService->company_name,
                    'contract_number' => $completedFirstService->contract_number,
                    'quotation_number' => $completedFirstService->quotation_number,
                    'room_id' => null,
                    'schedule_date' => $plan['date'],
                    'expected_date' => $plan['date'],
                    'period' => $plan['period'],
                    'service_frequency' => $plan['service_frequency'],
                    'service_period_type' => $plan['service_period_type'],
                    'reference_number' => $jobAdvice->job_advice_number,
                    'internal_notes' => "Service period {$plan['period']}/{$plan['total']} (auto-generated after first service){$plan['room_note']}",
                    'created_by' => Auth::id() ?? \App\Models\User::first()?->id,
                    'updated_by' => Auth::id() ?? \App\Models\User::first()?->id
                ];
                if ($storeSeriesInterval) {
                    $attributes['service_interval_days'] = $plan['interval_days'];
                }

                $service = JobSchedule::create($attributes);

                $this->syncJobScheduleRoomsFromJobAdvice($service, $jobAdvice, 'service_job_schedule_id', $plan['physical_room_ids'], $plan['ja_room_ids']);

                $servicesCreated[] = $service;
            }

            \Log::info("MOM13: Generated " . count($servicesCreated) . " remaining services across " . count($serviceSeries) . " frequency series for JA {$jobAdvice->job_advice_number}");

            return $servicesCreated;

        } catch (\Exception $e) {
            \Log::error("Failed to generate remaining services: " . $e->getMessage());
        } finally {
            $lock->release();
        }
    }

    /**
     * Rencana satu seri frekuensi: periode 2..N yang belum ada beserta tanggalnya. Dipakai oleh
     * generateAllRemainingServices() dan oleh dry-run repair, supaya hitungannya satu sumber.
     *
     * @param  array<int, array{rooms: \Illuminate\Support\Collection, rental: mixed, cadence: ?string}>  $serviceSeries
     * @param  array{periods: array<int, true>, conflicts: array<int, int>}  $seriesState
     */
    private function planServiceFrequencySeries(JobSchedule $completedFirstService, $jobAdvice, array $serviceSeries, int $seriesIndex, array $seriesState): array
    {
        $series = $serviceSeries[$seriesIndex];
        $seriesRooms = $series['rooms'];
        $serviceRental = $series['rental'];
        $totalServices = $this->calculateTotalServicePeriodsForRental($jobAdvice, $serviceRental);
        $serviceJobAdviceRoomIds = $seriesRooms->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

        $result = [
            'series_index' => $seriesIndex,
            'rental' => $serviceRental,
            'cadence' => $series['cadence'],
            'ja_room_ids' => $serviceJobAdviceRoomIds,
            'total' => $totalServices,
            'interval_days' => null,
            'existing_periods' => array_map('intval', array_keys($seriesState['periods'] ?? [])),
            'conflicts' => array_values(array_unique($seriesState['conflicts'] ?? [])),
            'skip' => null,
            'rows' => [],
        ];
        sort($result['existing_periods']);

        if (!$totalServices || $totalServices <= 1) {
            $result['skip'] = 'no_total';

            return $result;
        }

        if (!empty($result['conflicts'])) {
            $result['skip'] = 'conflict';

            return $result;
        }

        // Get service frequency info. Read frequency_months / frequency_times_per_month
        // directly from RentalServiceFrequency - do NOT re-derive from a string period
        // type, since seeded frequency names (e.g. "Freq 1x per 3 bulan") never match the
        // 'monthly'/'quarterly'/... keys below and silently fell back to monthly (bug: a
        // 3-month rental generated 12 monthly services instead of 4 quarterly ones).
        $serviceFrequencyObj = $serviceRental?->serviceFrequency;
        $serviceFrequency = (int) ($serviceFrequencyObj?->frequency_times_per_month ?? 1);
        $frequencyMonths = max(1, (int) ($serviceFrequencyObj?->frequency_months ?? 1));
        // Informational only now (display/debugging) - scheduling math uses
        // $frequencyMonths/$serviceFrequency directly, not this string. Seri tambahan
        // memakai nama frekuensinya sendiri, bukan milik service pertama.
        $servicePeriodType = $seriesIndex === 0
            ? ($completedFirstService->service_period_type ?? $serviceFrequencyObj?->name ?? 'monthly')
            : ($serviceFrequencyObj?->name ?? $completedFirstService->service_period_type ?? 'monthly');

        $servicePhysicalRoomIds = $seriesRooms
            ->map(fn ($jaRoom) => $this->getJobAdviceRoomPhysicalRoomId($jaRoom))
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        // Build room list
        $roomNames = $seriesRooms
            ->pluck('room_name')
            ->filter()
            ->toArray();
        $roomListNote = count($roomNames) > 0
            ? "\n[Rooms: " . implode(', ', $roomNames) . "]"
            : '';
        if (count($serviceSeries) > 1 && $serviceRental?->rental_name) {
            $roomListNote .= "\n[Rental: {$serviceRental->rental_name}]";
        }

        // Base date is the first service date
        $baseDate = \Carbon\Carbon::parse($completedFirstService->schedule_date);

        // Determince Interval Logic
        $frequencyTimes = max(1, $serviceFrequency);
        $useDayInterval = $frequencyTimes > 1;
        $intervalDays = 0;

        if ($useDayInterval) {
            // Formula: (30 days * frequency_months) / frequency_times
            $daysInPeriod = 30 * $frequencyMonths;
            $intervalDays = floor($daysInPeriod / $frequencyTimes);
        }

        $result['interval_days'] = JobSchedule::serviceSeriesIntervalDays($frequencyMonths, $frequencyTimes);

        // Generate remaining services (period 2 to totalServices)
        for ($period = 2; $period <= $totalServices; $period++) {
            // Check if this period already exists for this series
            if (isset($seriesState['periods'][$period])) {
                continue;
            }

            $serviceDate = $useDayInterval
                ? $baseDate->copy()->addDays(($period - 1) * $intervalDays)
                : $baseDate->copy()->addMonths(($period - 1) * $frequencyMonths);

            $result['rows'][] = [
                'date' => $serviceDate,
                'series_index' => $seriesIndex,
                'period' => $period,
                'total' => $totalServices,
                'service_frequency' => $serviceFrequency,
                'service_period_type' => $servicePeriodType,
                'interval_days' => $result['interval_days'],
                'room_note' => $roomListNote,
                'ja_room_ids' => $serviceJobAdviceRoomIds,
                'physical_room_ids' => $servicePhysicalRoomIds,
            ];
        }

        return $result;
    }

    /**
     * Gambaran seri frekuensi service untuk satu service pertama yang sudah selesai (dipakai
     * operational:repair-multi-frequency-room-services). Hanya membaca.
     *
     * @param  bool  $assumeConflictsResolved  rencanakan seolah job lama yang menautkan beberapa
     *         seri sudah dirapikan (rental seri lain sudah dilepas).
     * @return array<int, array<string, mixed>>
     */
    public function describeServiceFrequencySeries(JobSchedule $completedFirstService, $jobAdvice, bool $assumeConflictsResolved = false): array
    {
        $eligibleRoomIds = $this->getFinalizedRoomIdsForSchedule($completedFirstService);
        if (empty($eligibleRoomIds)) {
            return [];
        }

        $serviceEligibleRooms = $this->getServiceEligibleJobAdviceRoomsForSchedule($completedFirstService, $jobAdvice, $eligibleRoomIds);
        if ($serviceEligibleRooms->isEmpty()) {
            return [];
        }

        $serviceSeries = $this->groupServiceRoomsIntoFrequencySeries($serviceEligibleRooms);
        $existingBySeries = $this->existingServicePeriodsBySeries($jobAdvice, $serviceSeries);

        $described = [];
        foreach (array_keys($serviceSeries) as $seriesIndex) {
            $state = $existingBySeries[$seriesIndex] ?? ['periods' => [], 'conflicts' => []];
            $conflicts = array_values(array_unique($state['conflicts']));
            if ($assumeConflictsResolved) {
                $state['conflicts'] = [];
            }

            $plan = $this->planServiceFrequencySeries($completedFirstService, $jobAdvice, $serviceSeries, $seriesIndex, $state);
            $plan['conflicts'] = $conflicts;
            $described[] = $plan;
        }

        return $described;
    }

    /**
     * Kunci ritme service rental: "bulan x kali-per-bulan" dari RentalServiceFrequency, null bila
     * rental/frekuensinya tak terbaca.
     */
    private function serviceFrequencyCadenceKey($jaRoom): ?string
    {
        $frequency = $jaRoom?->rentalProduct?->serviceFrequency;
        if (!$frequency) {
            return null;
        }

        return max(1, (int) ($frequency->frequency_months ?? 1)).'x'.max(1, (int) ($frequency->frequency_times_per_month ?? 1));
    }

    /**
     * QA batch 4 (27 Nov 2026): kelompokkan baris rental JA yang layak service menjadi seri per
     * frekuensi service. Seri ke-0 selalu milik rental PERTAMA (perilaku lama); rental tanpa
     * frekuensi terbaca ikut seri ke-0 seperti dulu. Rental berfrekuensi lain mendapat seri sendiri.
     *
     * @return array<int, array{rooms: \Illuminate\Support\Collection, rental: mixed, cadence: ?string}>
     */
    private function groupServiceRoomsIntoFrequencySeries(\Illuminate\Support\Collection $serviceEligibleRooms): array
    {
        $primaryKey = $this->serviceFrequencyCadenceKey($serviceEligibleRooms->first()) ?? 'none';
        $groups = [];

        foreach ($serviceEligibleRooms as $jaRoom) {
            $key = $this->serviceFrequencyCadenceKey($jaRoom) ?? $primaryKey;
            $groups[$key][] = $jaRoom;
        }

        // Seri rental pertama tetap di depan, sisanya mengikuti urutan baris JA.
        $ordered = [$primaryKey => $groups[$primaryKey] ?? []] + $groups;

        $series = [];
        foreach ($ordered as $key => $rooms) {
            if (empty($rooms)) {
                continue;
            }

            $rooms = collect($rooms)->values();
            $series[] = [
                'rooms' => $rooms,
                'rental' => $rooms->first()?->rentalProduct,
                'cadence' => $key === 'none' ? null : $key,
            ];
        }

        return $series;
    }

    /**
     * Periode service yang sudah ada per seri. Job lama (sebelum perbaikan QA batch 4) bisa
     * menautkan rental beberapa seri sekaligus; job seperti itu dihitung milik seri pertama yang
     * ditautkannya (seri yang dulu menentukan tanggalnya), dan dicatat sebagai konflik untuk seri
     * lain supaya rental itu tidak dijadwalkan dua kali.
     *
     * @param  array<int, array{rooms: \Illuminate\Support\Collection}>  $serviceSeries
     * @return array<int, array{periods: array<int, true>, conflicts: array<int, int>}>
     */
    private function existingServicePeriodsBySeries($jobAdvice, array $serviceSeries): array
    {
        $seriesByJobAdviceRoomId = [];
        foreach ($serviceSeries as $seriesIndex => $series) {
            foreach ($series['rooms'] as $jaRoom) {
                $seriesByJobAdviceRoomId[(int) $jaRoom->id] = $seriesIndex;
            }
        }

        $state = [];
        foreach (array_keys($serviceSeries) as $seriesIndex) {
            $state[$seriesIndex] = ['periods' => [], 'conflicts' => []];
        }

        if (empty($seriesByJobAdviceRoomId)) {
            return $state;
        }

        $jobs = JobSchedule::query()
            ->where('job_advice_id', $jobAdvice->id)
            ->whereIn('type', ['service', 'service_first', 'service_routine'])
            ->whereHas('jobScheduleRooms.rentals', function ($query) use ($seriesByJobAdviceRoomId) {
                $query->whereIn('job_advice_room_id', array_keys($seriesByJobAdviceRoomId));
            })
            ->with('jobScheduleRooms.rentals')
            ->get();

        foreach ($jobs as $job) {
            $linkedSeries = $job->jobScheduleRooms
                ->flatMap(fn ($room) => $room->rentals->pluck('job_advice_room_id'))
                ->map(fn ($id) => $seriesByJobAdviceRoomId[(int) $id] ?? null)
                ->filter(fn ($index) => $index !== null)
                ->unique()
                ->sort()
                ->values();

            if ($linkedSeries->isEmpty()) {
                continue;
            }

            $owner = (int) $linkedSeries->first();
            $period = (int) ($job->period ?: (strtolower((string) $job->type) === 'service_first' ? 1 : 0));
            if ($period > 0) {
                $state[$owner]['periods'][$period] = true;
            }

            // Service pertama memang menautkan semua rental ruangan — itu bukan konflik.
            if ($period > 1) {
                foreach ($linkedSeries->slice(1) as $otherIndex) {
                    $state[(int) $otherIndex]['conflicts'][] = (int) $job->id;
                }
            }
        }

        return $state;
    }

    /**
     * @param  array<int, int>|null  $allowedPhysicalRoomIds  bila diisi, hanya ruangan fisik ini yang
     *         dibuatkan Job Check (dipakai saat JA trial berasal dari revisi SQ lain: hanya ruangan
     *         yang benar-benar masuk kontrak).
     */
    public function generateUnitOnlyCheckSchedulesAfterInstall(JobSchedule $completedInstallJob, $jobAdvice, ?array $allowedPhysicalRoomIds = null): array
    {
        $createdChecks = [];

        try {
            $completedRoomIds = $this->getFinalizedRoomIdsForSchedule($completedInstallJob);

            if (empty($completedRoomIds)) {
                return $createdChecks;
            }

            $jobAdvice->loadMissing([
                'rooms.rentalProduct.serviceFrequency',
                'rooms.rentalProduct.rentalDetails.productCategory',
                'rooms.rentalProduct.rentalDetails.productType',
                'rooms.rentalProduct.rentalDetails.masterProduct.productCategory',
                'rooms.rentalProduct.rentalDetails.masterProduct.productType',
                'rooms.rentalProduct.rentalDetails.allowedProducts.productCategory',
                'rooms.rentalProduct.rentalDetails.allowedProducts.productType',
                'rooms.contractRoom.room',
                'rooms.quotationRoom.room',
                'contract',
            ]);

            $unitOnlyRooms = $jobAdvice->rooms
                ->filter(function ($jaRoom) use ($completedRoomIds, $allowedPhysicalRoomIds) {
                    $physicalRoomId = $this->getJobAdviceRoomPhysicalRoomId($jaRoom);

                    return $this->jobAdviceRoomShouldGenerateUnitOnlyCheck($jaRoom)
                        && $physicalRoomId
                        && in_array((int) $physicalRoomId, $completedRoomIds, true)
                        && ($allowedPhysicalRoomIds === null || in_array((int) $physicalRoomId, $allowedPhysicalRoomIds, true));
                })
                ->groupBy(fn ($jaRoom) => (int) $this->getJobAdviceRoomPhysicalRoomId($jaRoom));

            foreach ($unitOnlyRooms as $physicalRoomId => $roomsInGroup) {
                $jaRoomIds = $roomsInGroup->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
                $rentalProductIds = $roomsInGroup
                    ->pluck('rental_product_id')
                    ->filter()
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values()
                    ->all();
                $existingCheckPeriods = JobSchedule::where('job_advice_id', $jobAdvice->id)
                    ->whereIn('type', ['service', 'service_first', 'service_routine'])
                    ->whereNotIn('status', ['cancelled', 'undone'])
                    ->where(function ($query) use ($jaRoomIds, $physicalRoomId, $rentalProductIds) {
                        $query->whereHas('jobScheduleRooms', function ($roomQuery) use ($jaRoomIds, $physicalRoomId, $rentalProductIds) {
                            $roomQuery->where('room_id', (int) $physicalRoomId)
                                ->where(function ($roomScope) use ($jaRoomIds, $rentalProductIds) {
                                    $roomScope->whereIn('job_advice_room_id', $jaRoomIds);

                                    $roomScope->orWhereHas('rentals', function ($rentalQuery) use ($jaRoomIds) {
                                        $rentalQuery->whereIn('job_advice_room_id', $jaRoomIds);
                                    });

                                    if (!empty($rentalProductIds)) {
                                        $roomScope->orWhereHas('jobAdviceRoom', function ($jaRoomQuery) use ($rentalProductIds) {
                                            $jaRoomQuery->whereIn('rental_product_id', $rentalProductIds);
                                        })->orWhereHas('rentals.jobAdviceRoom', function ($jaRoomQuery) use ($rentalProductIds) {
                                            $jaRoomQuery->whereIn('rental_product_id', $rentalProductIds);
                                        });
                                    }
                                });
                        });
                    })
                    ->get(['id', 'type', 'period'])
                    ->mapWithKeys(function ($job) {
                        $period = (int) ($job->period ?: (strtolower((string) $job->type) === 'service_first' ? 1 : 0));

                        return $period > 0 ? [$period => true] : [];
                    });

                // When this generator is re-entered from a completed first check (a unit-only
                // Service JA stores its first job as service_routine, sometimes without a period),
                // treat that completed schedule as occupying its period so we don't recreate it.
                $completedType = strtolower(trim((string) $completedInstallJob->type));
                if (in_array($completedType, ['service', 'service_first', 'service_routine'], true)) {
                    $existingCheckPeriods->put((int) ($completedInstallJob->period ?: 1), true);
                }

                $firstJaRoom = $roomsInGroup->first();
                $rental = $firstJaRoom->rentalProduct;
                $frequency = $rental?->serviceFrequency;
                $totalChecks = $this->calculateTotalServicePeriodsForRental($jobAdvice, $rental);

                if ($totalChecks <= 0) {
                    continue;
                }

                $firstPeriodToGenerate = in_array($completedType, ['service', 'service_first', 'service_routine'], true) ? 1 : 2;

                for ($period = $firstPeriodToGenerate; $period <= $totalChecks; $period++) {
                    if ($existingCheckPeriods->has($period)) {
                        continue;
                    }

                    $scheduleDate = $this->calculateScheduleDateForPeriod(
                        $completedInstallJob->ba_date ?? $completedInstallJob->schedule_date ?? $jobAdvice->expected_date,
                        $period,
                        $frequency
                    );

                    $checkSchedule = JobSchedule::create([
                        'job_number' => null,
                        'type' => $period === 1 ? 'service_first' : 'service_routine',
                        'status' => 'scheduled',
                        'job_advice_id' => $jobAdvice->id,
                        'building_id' => $completedInstallJob->building_id,
                        'building_name' => $completedInstallJob->building_name,
                        'room_id' => (int) $physicalRoomId,
                        'room_name' => $firstJaRoom->room_name,
                        'company_name' => $completedInstallJob->company_name,
                        'contract_number' => $completedInstallJob->contract_number,
                        'quotation_number' => $completedInstallJob->quotation_number,
                        'schedule_date' => $scheduleDate->format('Y-m-d'),
                        'expected_date' => $scheduleDate->format('Y-m-d'),
                        'period' => $period,
                        'service_frequency' => $frequency?->frequency_times_per_month ?? $frequency?->frequency_months ?? null,
                        'service_period_type' => $frequency?->name ?? 'monthly',
                        'internal_notes' => "Auto-generated Check period {$period}/{$totalChecks} after install job {$completedInstallJob->job_number}",
                        'reference_number' => $jobAdvice->job_advice_number,
                        'material_checked' => true,
                        'material_checked_at' => now(),
                        'created_by' => Auth::id() ?? \App\Models\User::first()?->id,
                        'updated_by' => Auth::id() ?? \App\Models\User::first()?->id,
                    ]);

                    $checkRoom = \App\Models\JobScheduleRoom::create([
                        'job_schedule_id' => $checkSchedule->id,
                        'job_advice_room_id' => $firstJaRoom->id,
                        'room_name' => $firstJaRoom->room_name,
                        'room_id' => (int) $physicalRoomId,
                        'status' => \App\Models\JobScheduleRoom::STATUS_PENDING,
                        'material_return_status' => \App\Models\JobScheduleRoom::MATERIAL_RETURN_NOT_REQUIRED,
                        'notes' => "Unit-only check generated after install completion",
                        'created_by' => Auth::id() ?? \App\Models\User::first()?->id,
                        'updated_by' => Auth::id() ?? \App\Models\User::first()?->id,
                    ]);

                    $isPrimary = true;
                    foreach ($roomsInGroup as $roomToLink) {
                        \App\Models\JobScheduleRoomRental::create([
                            'job_schedule_room_id' => $checkRoom->id,
                            'job_advice_room_id' => $roomToLink->id,
                            'is_primary' => $isPrimary,
                        ]);
                        $isPrimary = false;

                        if ($period === 1) {
                            $roomToLink->update([
                                'service_job_schedule_id' => $checkSchedule->id,
                                'rental_has_service' => false,
                                'unit_already_installed' => true,
                                'updated_by' => Auth::id(),
                            ]);
                        }
                    }

                    $createdChecks[] = $checkSchedule;
                }
            }
        } catch (\Exception $e) {
            \Log::error("Failed to generate unit-only check schedules after install {$completedInstallJob->id}: " . $e->getMessage());
        }

        return $createdChecks;
    }

    private function getFinalizedRoomIdsForSchedule(JobSchedule $jobSchedule): array
    {
        $jobSchedule->loadMissing('jobScheduleRooms');

        $completedRoomIds = $jobSchedule->jobScheduleRooms
            ->where('status', \App\Models\JobScheduleRoom::STATUS_COMPLETED)
            ->pluck('room_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        if (!empty($completedRoomIds)) {
            return $completedRoomIds;
        }

        if (!in_array(strtolower((string) $jobSchedule->status), ['completed', 'done_job', 'selesai'], true)) {
            return [];
        }

        $linkedRoomIds = $jobSchedule->jobScheduleRooms
            ->pluck('room_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        if (!empty($linkedRoomIds)) {
            return $linkedRoomIds;
        }

        return $jobSchedule->room_id ? [(int) $jobSchedule->room_id] : [];
    }

    private function jobAdviceRoomShouldGenerateUnitOnlyCheck($jaRoom): bool
    {
        $rental = $jaRoom->rentalProduct;
        $rentalType = strtolower(trim((string) ($rental?->rental_type ?? '')));

        if ($rentalType === 'unit_only') {
            return true;
        }

        if ($rentalType === 'refill_only') {
            return false;
        }

        $composition = $this->detectRentalMaterialCompositionForCheck($rental);

        return $composition['has_unit'] && !$composition['has_non_unit'];
    }

    private function detectRentalMaterialCompositionForCheck($rental): array
    {
        $hasUnit = false;
        $hasNonUnit = false;

        if (!$rental) {
            return ['has_unit' => false, 'has_non_unit' => false];
        }

        $rental->loadMissing([
            'rentalDetails.productCategory',
            'rentalDetails.productType',
            'rentalDetails.masterProduct.productCategory',
            'rentalDetails.masterProduct.productType',
            'rentalDetails.allowedProducts.productCategory',
            'rentalDetails.allowedProducts.productType',
        ]);

        foreach ($rental->rentalDetails as $detail) {
            $isUnit = $this->rentalDetailIsUnitForCheck($detail);

            if ($isUnit === true) {
                $hasUnit = true;
            } elseif ($isUnit === false) {
                $hasNonUnit = true;
            }

            if ($hasUnit && $hasNonUnit) {
                break;
            }
        }

        return ['has_unit' => $hasUnit, 'has_non_unit' => $hasNonUnit];
    }

    private function rentalDetailIsUnitForCheck($detail): ?bool
    {
        if ($detail->productCategory && $detail->productCategory->is_unit !== null) {
            return (bool) $detail->productCategory->is_unit;
        }

        if ($detail->productType && $detail->productType->is_unit !== null) {
            return (bool) $detail->productType->is_unit;
        }

        $product = $detail->masterProduct;
        if ($product) {
            if ($product->productCategory && $product->productCategory->is_unit !== null) {
                return (bool) $product->productCategory->is_unit;
            }

            if ($product->productType && $product->productType->is_unit !== null) {
                return (bool) $product->productType->is_unit;
            }
        }

        $allowedProduct = $detail->effectiveAllowedProducts()->first();
        if ($allowedProduct) {
            if ($allowedProduct->productCategory && $allowedProduct->productCategory->is_unit !== null) {
                return (bool) $allowedProduct->productCategory->is_unit;
            }

            if ($allowedProduct->productType && $allowedProduct->productType->is_unit !== null) {
                return (bool) $allowedProduct->productType->is_unit;
            }
        }

        return null;
    }

    private function calculateTotalServicePeriodsForRental($jobAdvice, $rental): int
    {
        if (!$rental || !$rental->serviceFrequency || !$jobAdvice->contract?->start_date || !$jobAdvice->contract?->end_date) {
            return 0;
        }

        $frequencyTimesPerMonth = max(1, (int) ($rental->serviceFrequency->frequency_times_per_month ?? 1));
        // Multi-month interval (e.g. "1x per 3 bulan" = frequency_months 3): a service
        // happens every N months, not every month. Without dividing by this, a 12-month
        // contract always produced 12 services regardless of the rental's interval (bug:
        // quarterly/4-monthly rentals generated monthly services instead of 4x/3x a year).
        $frequencyMonths = max(1, (int) ($rental->serviceFrequency->frequency_months ?? 1));
        $startDate = \Carbon\Carbon::parse($jobAdvice->contract->start_date);
        $endDate = \Carbon\Carbon::parse($jobAdvice->contract->end_date);
        // Cast to int: this Carbon version's diffInMonths() returns a fractional
        // month count (e.g. 11.97 for a 1-day-short year), which would otherwise
        // push ceil() to the wrong period count.
        $rentalPeriodMonths = (int) $startDate->diffInMonths($endDate) + 1;

        return $frequencyTimesPerMonth * (int) ceil($rentalPeriodMonths / $frequencyMonths);
    }

    private function calculateScheduleDateForPeriod($baseDate, int $period, $serviceFrequency): \Carbon\Carbon
    {
        $baseDate = \Carbon\Carbon::parse($baseDate ?: now());

        if ($serviceFrequency?->frequency_times_per_month && $serviceFrequency->frequency_times_per_month > 0) {
            $frequencyTimes = (int) $serviceFrequency->frequency_times_per_month;
            // The interval matters here too. frequency_times_per_month is NOT NULL
            // DEFAULT 1, so this branch is always taken and the frequency_months
            // fallback below is unreachable -- without multiplying by the interval,
            // "1x per 2 months" (2M1X) got scheduled one month apart, packing a
            // year's six services into the first six months. The count was already
            // correct (see calculateTotalServicePeriodsForRental); only the spacing
            // was wrong.
            $frequencyMonths = max(1, (int) ($serviceFrequency->frequency_months ?? 1));
            $monthsToAdd = intdiv($period - 1, $frequencyTimes) * $frequencyMonths;
            $serviceIndexInMonth = ($period - 1) % $frequencyTimes;
            $targetMonth = $baseDate->copy()->addMonths($monthsToAdd);

            if ($frequencyTimes > 1 && $serviceIndexInMonth > 0) {
                $daysPerService = floor($targetMonth->daysInMonth / $frequencyTimes);
                return $targetMonth->addDays($serviceIndexInMonth * $daysPerService);
            }

            return $targetMonth;
        }

        $frequencyMonths = (int) ($serviceFrequency?->frequency_months ?? 1);
        return $baseDate->copy()->addMonths(($period - 1) * max(1, $frequencyMonths));
    }
    
    /**
     * DEPRECATED: Auto-generate first service schedule when install job is completed
     * Now first service is created together with install job
     */
    private function autoGenerateFirstServiceSchedule(JobSchedule $completedInstallJob, $jobAdvice)
    {
        try {
            // Check if first service already exists
            $existingFirstService = JobSchedule::where('job_advice_id', $jobAdvice->id)
                ->where('type', 'service')
                ->where('period', 1)
                ->first();
            
            if ($existingFirstService) {
                \Log::info("First service schedule already exists for Job Advice {$jobAdvice->job_advice_number}. Skipping.");
                return;
            }
            
            // Load rental product to get service frequency
            $jobAdvice->load(['rooms.rentalProduct.serviceFrequency', 'contract']);
            
            // Get service frequency from rental
            $serviceFrequency = null;
            $servicePeriodType = 'monthly'; // default
            
            if ($jobAdvice->rooms && $jobAdvice->rooms->isNotEmpty()) {
                $firstRoom = $jobAdvice->rooms->first();
                if ($firstRoom->rentalProduct && $firstRoom->rentalProduct->serviceFrequency) {
                    $sf = $firstRoom->rentalProduct->serviceFrequency;
                    $serviceFrequency = $sf->frequency_times_per_month ?? 1;
                    
                    // Determine period type based on frequency_months
                    if ($sf->frequency_months == 1) {
                        $servicePeriodType = 'monthly';
                    } elseif ($sf->frequency_months == 2) {
                        $servicePeriodType = 'bi_monthly';
                    } elseif ($sf->frequency_months == 3) {
                        $servicePeriodType = 'quarterly';
                    } elseif ($sf->frequency_months == 6) {
                        $servicePeriodType = 'semi_annually';
                    } elseif ($sf->frequency_months >= 12) {
                        $servicePeriodType = 'annually';
                    }
                }
            }
            
            // Calculate first service date based on service period type
            $installCompletedDate = $completedInstallJob->completed_at ?? $completedInstallJob->schedule_date ?? now();
            $firstServiceDate = match($servicePeriodType) {
                'monthly' => \Carbon\Carbon::parse($installCompletedDate)->addMonth(),
                'bi_monthly' => \Carbon\Carbon::parse($installCompletedDate)->addMonths(2),
                'quarterly' => \Carbon\Carbon::parse($installCompletedDate)->addMonths(3),
                'semi_annually' => \Carbon\Carbon::parse($installCompletedDate)->addMonths(6),
                'annually' => \Carbon\Carbon::parse($installCompletedDate)->addYear(),
                default => \Carbon\Carbon::parse($installCompletedDate)->addMonth()
            };
            
            // Generate job number
            $jobNumber = $this->generateJobNumber('service', $jobAdvice, $firstServiceDate);
            
            // Build room list for internal_notes
            $roomNames = $jobAdvice->rooms->pluck('room_name')->filter()->toArray();
            $roomListNote = count($roomNames) > 0 
                ? "\n[Rooms: " . implode(', ', $roomNames) . "]"
                : '';
            
            // Create first service schedule
            $firstServiceSchedule = JobSchedule::create([
                'job_number' => $jobNumber,
                'type' => 'service',
                'status' => 'scheduled',
                'job_advice_id' => $jobAdvice->id,
                'building_id' => $completedInstallJob->building_id,
                'building_name' => $completedInstallJob->building_name,
                'company_name' => $completedInstallJob->company_name,
                'contract_number' => $completedInstallJob->contract_number,
                'quotation_number' => $completedInstallJob->quotation_number,
                'room_id' => null, // All rooms via job_advice_id
                'schedule_date' => $firstServiceDate,
                'expected_date' => $firstServiceDate,
                'period' => 1, // First service
                'service_frequency' => $serviceFrequency,
                'service_period_type' => $servicePeriodType,
                'internal_notes' => "Auto-generated first service from install job {$completedInstallJob->job_number}.{$roomListNote}",
                'created_by' => Auth::id() ?? \App\Models\User::first()?->id,
                'updated_by' => Auth::id() ?? \App\Models\User::first()?->id
            ]);
            
            // Link only rooms that were actually completed by this install job.
            foreach ($jobAdvice->rooms as $jaRoom) {
                $physicalRoomId = $this->getJobAdviceRoomPhysicalRoomId($jaRoom);
                if (! $physicalRoomId || ! in_array((int) $physicalRoomId, array_map('intval', $eligibleRoomIds), true)) {
                    continue;
                }

                if (!$jaRoom->service_job_schedule_id) {
                    $jaRoom->update(['service_job_schedule_id' => $firstServiceSchedule->id]);
                }
            }
            
            // Calculate service interval
            if ($firstServiceSchedule->service_frequency) {
                $firstServiceSchedule->calculateServiceInterval();
            }
            
            \Log::info("MOM13: Auto-generated first service schedule {$firstServiceSchedule->job_number} for Job Advice {$jobAdvice->job_advice_number} on {$firstServiceDate->format('Y-m-d')}");
            
            return $firstServiceSchedule;
            
        } catch (\Exception $e) {
            \Log::error("Failed to auto-generate first service schedule for install job {$completedInstallJob->job_number}: " . $e->getMessage());
            // Don't throw - non-critical error
        }
    }
    
    /**
     * Auto-generate next service schedule when service job is completed
     * 
     * "ketika service period nya misal sebulan sekali, dia akan otomatis generate service selanjutnya jika bulannya sudah tiba"
     */
    private function autoGenerateNextServiceSchedule(JobSchedule $completedServiceJob, $jobAdvice)
    {
        try {
            // Check if next service schedule already exists
            $nextServiceDate = $this->calculateNextServiceDate($completedServiceJob);
            
            if (!$nextServiceDate) {
                \Log::info("Cannot calculate next service date for service job {$completedServiceJob->job_number}. Skipping.");
                return;
            }

            // Check if service schedule already exists for this date and job advice
            $existingServiceSchedule = JobSchedule::where('job_advice_id', $jobAdvice->id)
                ->where('type', 'service')
                ->whereDate('schedule_date', $nextServiceDate->toDateString())
                ->first();
            
            if ($existingServiceSchedule) {
                \Log::info("Next service schedule already exists for Job Advice {$jobAdvice->job_advice_number} on {$nextServiceDate->format('Y-m-d')}. Skipping.");
                return;
            }

            // Generate job number with proper CSR code
            $jobNumber = $this->generateJobNumber('service', $jobAdvice, $nextServiceDate);
            
            // MOM8: Calculate next period number (urutan service ke berapa)
            // Period = urutan service (1, 2, 3, dst), bukan service_frequency
            $nextPeriod = null;
            if ($completedServiceJob->period) {
                // If current period is numeric, increment it
                $nextPeriod = is_numeric($completedServiceJob->period) ? ((int)$completedServiceJob->period) + 1 : null;
            } else {
                // If no period set, count existing service jobs for same contract/room
                $contractRoom = null;
                if ($jobAdvice->contract_id && $completedServiceJob->room_id) {
                    // Try to find contract room by room_id
                    $contractRoom = \App\Models\ContractRoom::where('room_id', $completedServiceJob->room_id)
                        ->whereHas('contract', function($q) use ($jobAdvice) {
                            $q->where('id', $jobAdvice->contract_id);
                        })
                        ->first();
                }
                
                if ($contractRoom) {
                    $existingServiceCount = \App\Models\JobSchedule::whereHas('jobAdvice', function($q) use ($jobAdvice) {
                            $q->where('contract_id', $jobAdvice->contract_id);
                        })
                        ->whereHas('jobAdvice.rooms', function($q) use ($contractRoom) {
                            $q->where('contract_room_id', $contractRoom->id);
                        })
                        ->where('type', 'service')
                        ->where('status', 'completed')
                        ->count();
                    $nextPeriod = $existingServiceCount + 1;
                } else {
                    // Fallback: use 1 if cannot determine
                    $nextPeriod = 1;
                }
            }

            $completedServiceJob->loadMissing('jobScheduleRooms');
            $eligibleRoomIds = $completedServiceJob->jobScheduleRooms
                ->where('status', \App\Models\JobScheduleRoom::STATUS_COMPLETED)
                ->pluck('room_id')
                ->filter()
                ->unique()
                ->values()
                ->all();

            if (empty($eligibleRoomIds)) {
                \Log::warning("No completed rooms found for service {$completedServiceJob->job_number}. Skipping next service generation.");
                return;
            }
            
            // Create next service schedule with same details as completed service
            $nextServiceSchedule = JobSchedule::create([
                'job_number' => $jobNumber,
                'type' => 'service',
                'status' => 'scheduled',
                'job_advice_id' => $jobAdvice->id,
                'building_id' => $completedServiceJob->building_id,
                'building_name' => $completedServiceJob->building_name,
                'company_name' => $completedServiceJob->company_name,
                'contract_number' => $completedServiceJob->contract_number,
                'room_id' => $completedServiceJob->room_id,
                'schedule_date' => $nextServiceDate,
                'expected_date' => $nextServiceDate,
                'period' => $nextPeriod, // MOM8: Urutan service ke berapa (1, 2, 3, dst), bukan service_frequency
                'service_frequency' => $completedServiceJob->service_frequency, // MOM8: Diambil dari MasterRental
                'service_period_type' => $completedServiceJob->service_period_type, // MOM8: Diambil dari MasterRental
                'internal_notes' => "Auto-generated next service schedule from completed service {$completedServiceJob->job_number}. Service period: {$completedServiceJob->getServicePeriodTypeLabel()}",
                'created_by' => \App\Models\User::first()?->id ?? null, // Use first user or null
                'updated_by' => \App\Models\User::first()?->id ?? null
            ]);

            // Calculate service interval if service frequency is provided
            if ($nextServiceSchedule->service_frequency) {
                $nextServiceSchedule->calculateServiceInterval();
            }

            $this->syncJobScheduleRoomsFromJobAdvice($nextServiceSchedule, $jobAdvice, 'service_job_schedule_id', $eligibleRoomIds);
            
            \Log::info("Auto-generated next service schedule {$nextServiceSchedule->job_number} for JA {$jobAdvice->job_advice_number} on {$nextServiceDate->format('Y-m-d')}");
            
            return $nextServiceSchedule;
            
        } catch (\Exception $e) {
            \Log::error("Failed to auto-generate next service schedule for service job {$completedServiceJob->job_number}: " . $e->getMessage());
            // Don't throw - non-critical error
        }
    }

    /**
     * Calculate next service date based on service period type or frequency
     */
    private function calculateNextServiceDate(JobSchedule $completedServiceJob)
    {
        if (!$completedServiceJob->schedule_date) {
            return null;
        }

        $baseDate = $completedServiceJob->schedule_date->copy();
        
        // Use service_period_type if available (monthly, bi_monthly, quarterly, etc.)
        if ($completedServiceJob->service_period_type) {
            switch ($completedServiceJob->service_period_type) {
                case 'monthly':
                    return $baseDate->copy()->addMonth();
                case 'bi_monthly':
                    return $baseDate->copy()->addMonths(2);
                case 'quarterly':
                    return $baseDate->copy()->addMonths(3);
                case 'semi_annually':
                    return $baseDate->copy()->addMonths(6);
                case 'annually':
                    return $baseDate->copy()->addYear();
                default:
                    return $baseDate->copy()->addMonth(); // Default to monthly
            }
        }
        
        // Fallback: Use service_frequency if service_period_type is not available
        if ($completedServiceJob->service_frequency) {
            // Calculate based on service frequency (days per service)
            $intervalDays = $completedServiceJob->calculateServiceInterval();
            if ($intervalDays) {
                return $baseDate->copy()->addDays($intervalDays);
            }
            
            // Fallback calculation based on frequency number
            // service_frequency = 1 means once per month, 2 means twice per month, etc.
            $daysInMonth = 30; // Approximate
            $intervalDays = ceil($daysInMonth / $completedServiceJob->service_frequency);
            return $baseDate->copy()->addDays($intervalDays);
        }
        
        return null;
    }
    
    /**
     * MOM13: Generate job number with proper type code
     * IR = Installation Report (install)
     * IF = Installation Free (install_free)
     * CSR = Customer Service Report (service)
     * RV = Remove
     * RF = Remove Free
     * EXT = Extra / Change Unit
     * NR = Complain
     */
    private function generateJobNumber($type, $jobAdvice = null, $scheduleDate = null)
    {
        $typeLower = strtolower($type ?? '');
        $jobAdviceType = strtolower($jobAdvice->type ?? '');

        $documentType = match ($typeLower) {
            'install', 'install_free' => ($jobAdviceType === 'install_free' || $typeLower === 'install_free')
                ? 'installation_free'
                : 'installation_report',
            'check' => 'installation_report',
            'service', 'service_first', 'service_routine' => 'customer_service_report',
            'remove', 'removal' => 'remove',
            'remove_free', 'remove free' => 'remove_free',
            'change', 'change unit' => in_array($jobAdviceType, ['change_rental', 'change rental'], true)
                ? 'job_schedule_change_rental' // CHR (Tim 30 Nov 2026)
                : 'job_schedule_extra',
            'extra' => 'job_schedule_extra',
            'complain' => 'job_schedule_complain',
            default => 'job_schedule',
        };

        return app(\App\Services\DocumentNumberService::class)->generate(
            $documentType,
            null,
            null,
            $jobAdvice?->contract_id,
            $jobAdvice?->quotation_id,
            null,
            null,
            null,
            $scheduleDate
        );
    }
    
    /**
     * Helper to activate a job (status, job number, primary assignment) when a room is assigned a team.
     */
    private function activateJobFromRoomAssignment($job, $teamId)
    {
        // VALIDATION: Check if we can assign team
        $validation = $this->validateMakeAssignTeam($job);
        if ($validation !== true) {
            // Return validation error - caller should handle this
            return $validation;
        }

        $documentNumberService = new \App\Services\DocumentNumberService();

        // 1. Ensure JobAssignSchedule exists (Primary Team)
        // This is needed for autoCreateMaterialIssue and mobile visibility
        $jobAssignSchedule = \App\Models\JobAssignSchedule::where('job_schedule_id', $job->id)
            ->where('status', '!=', 'cancelled')
            ->first();

        if (!$jobAssignSchedule) {
            $jobAssignSchedule = \App\Models\JobAssignSchedule::create([
                'job_schedule_id' => $job->id,
                'team_id' => $teamId,
                'assigned_by' => auth()->id(),
                'assigned_date' => now()->toDateString(),
                'status' => 'assigned',
                'created_by' => auth()->id()
            ]);
            \Log::info("✅ Created primary JobAssignSchedule for Job #{$job->id} via Room Assignment (Team #{$teamId})");
        }

        // 2. Update status if it's new or needs to climb to assign_team
        // MOM: Handle climbing from material statuses, but PREVENT regression from advanced statuses
        $needsAssignTeamStatus = ['new_job', 'scheduled', 'assign_material', 'barang_siap_diambil', 'barang_dipersiapkan'];
        if (in_array($job->status, $needsAssignTeamStatus)) {
            $job->update(['status' => 'assign_team']);
        }

        // 3. Generate Job Number if missing or needs to be synchronized (Shared Job Number Logic)
        if (!$job->job_number) {
            $sharedJobNumber = null;
            
            // MOM: Try to find an existing Job Number from siblings (Same Context + Same Date + Same Team)
            // This enables merging of multiple rooms into one Job Number if assigned to same team on same day
            
            $date = $job->schedule_date ? $job->schedule_date->format('Y-m-d') : null;
            
            if ($date) {
                $existingJob = $this->findReusableAssignedJobNumberSource($job, $teamId);
                    
                if ($existingJob) {
                    $sharedJobNumber = $existingJob->job_number;
                    \Log::info("✅ reuse existing Shared Job Number {$sharedJobNumber} from Job #{$existingJob->id} for Job #{$job->id} (Team Match)");
                }
            }
            
            // If still no shared number found, generate NEW
            if (!$sharedJobNumber) {
                $job->loadMissing('jobAdvice', 'jobScheduleRooms.rentals.jobAdviceRoom.rentalProduct');
                $documentType = $this->documentTypeForJobSchedule($job);
                $sharedJobNumber = $documentNumberService->generate(
                    $documentType,
                    null,
                    $job->building_id,
                    $job->jobAdvice?->contract_id ?? null,
                    $job->jobAdvice?->quotation_id ?? null,
                    null,
                    null,
                    null,
                    $job->schedule_date
                );
                \Log::info("✅ Generated NEW Shared Job Number {$sharedJobNumber} for Job #{$job->id}");
            }
            
            $job->update(['job_number' => $sharedJobNumber, 'assign_date' => now()->toDateString()]);
        }

        // 4. Trigger Material Issue creation (idempotent inside autoCreateMaterialIssue)
        // REMOVED: Decoupled per user request. Use 'Material Assign' action instead.
        // $this->autoCreateMaterialIssue($jobAssignSchedule);

        // 5. Sync Team to Inventory Issuing
        $this->syncTeamToInventoryIssuing($job->id, $teamId);
    }

    private function ensureAssignedJobNumber(JobSchedule $job, int $teamId): void
    {
        if ($job->job_number) {
            return;
        }

        $documentNumberService = new \App\Services\DocumentNumberService();

        $sharedJobNumber = null;
        $date = $job->schedule_date ? $job->schedule_date->format('Y-m-d') : null;

        if ($date) {
            $existingJob = $this->findReusableAssignedJobNumberSource($job, $teamId);

            if ($existingJob) {
                $sharedJobNumber = $existingJob->job_number;
                \Log::info("âœ… reuse existing Shared Job Number {$sharedJobNumber} from Job #{$existingJob->id} for Job #{$job->id} (Team Match)");
            }
        }

        if (!$sharedJobNumber) {
            $job->loadMissing('jobAdvice', 'jobScheduleRooms.rentals.jobAdviceRoom.rentalProduct');
            $documentType = $this->documentTypeForJobSchedule($job);
            $sharedJobNumber = $documentNumberService->generate(
                $documentType,
                null,
                $job->building_id,
                $job->jobAdvice?->contract_id ?? null,
                $job->jobAdvice?->quotation_id ?? null,
                null,
                null,
                null,
                $job->schedule_date
            );
            \Log::info("âœ… Generated NEW Shared Job Number {$sharedJobNumber} for Job #{$job->id}");
        }

        $job->update([
            'job_number' => $sharedJobNumber,
            'assign_date' => $job->assign_date ?: now()->toDateString(),
        ]);
    }

    private function findReusableAssignedJobNumberSource(JobSchedule $job, int $teamId): ?JobSchedule
    {
        if (! $job->schedule_date) {
            return null;
        }

        $job->loadMissing('jobAdvice', 'jobScheduleRooms.rentals.jobAdviceRoom.rentalProduct');
        $documentType = $this->documentTypeForJobSchedule($job);

        return JobSchedule::query()
            ->where('job_advice_id', $job->job_advice_id)
            ->where('building_id', $job->building_id)
            ->where('type', $job->type)
            ->whereDate('schedule_date', $job->schedule_date->format('Y-m-d'))
            ->where('id', '!=', $job->id)
            ->whereNotNull('job_number')
            ->whereHas('jobAssignSchedules', function ($query) use ($teamId) {
                $query->where('team_id', $teamId)
                    ->where('status', '!=', 'cancelled');
            })
            ->with(['jobAdvice', 'jobScheduleRooms.rentals.jobAdviceRoom.rentalProduct'])
            ->get()
            ->reject(fn (JobSchedule $candidate) => $this->isPartialCompletionFollowUpSource($job, $candidate))
            ->first(fn (JobSchedule $candidate) => $this->documentTypeForJobSchedule($candidate) === $documentType);
    }

    /**
     * A partial-completion follow-up job must never reuse (share) the job_number of the
     * source job it was split off from. The source job is still an independent, unfinished
     * job (e.g. status "meninggalkan_lokasi") and sharing its job_number with the follow-up
     * makes the mobile/web clients treat both rows as one job, breaking arrival/start/verify
     * flows for whichever one loads second (see internal_notes "Lanjutan dari Job ..." marker
     * set in JobWebCompletionService::findOrCreatePartialCompletionFollowUpJob()).
     */
    private function isPartialCompletionFollowUpSource(JobSchedule $followUp, JobSchedule $candidate): bool
    {
        if (empty($candidate->job_number)) {
            return false;
        }

        return str_starts_with((string) $followUp->internal_notes, "Lanjutan dari Job {$candidate->job_number}");
    }

    /** Pindahkan room terpilih ke job baru (salinan job asal); job asal tetap memegang room lainnya. */
    private function splitRoomsIntoNewJob(JobSchedule $jobSchedule, array $roomIds): JobSchedule
    {
        $clonedJob = $jobSchedule->replicate();
        $clonedJob->ba_date = null;
        $clonedJob->ba_number = null;
        $clonedJob->completed_at = null;
        $clonedJob->save();

        \App\Models\JobScheduleRoom::whereIn('id', $roomIds)
            ->update(['job_schedule_id' => $clonedJob->id]);

        return $clonedJob;
    }

    /**
     * Suspend/Unsuspend/DPF dari Room View hanya mengenai room yang dicentang (DR 29 Des 2026,
     * ADS-AG/26-09/0182: 1 job berisi 9 room, centang 1 room men-suspend semuanya). Tanpa pilihan
     * room, atau bila semua room job dicentang, job-nya sendiri yang dipakai.
     */
    private function jobForSelectedRooms(JobSchedule $jobSchedule, array $roomIds): JobSchedule
    {
        $roomIds = array_values(array_unique(array_map('intval', $roomIds)));
        if ($roomIds === []) {
            return $jobSchedule;
        }

        return DB::transaction(function () use ($jobSchedule, $roomIds) {
            $rooms = \App\Models\JobScheduleRoom::where('job_schedule_id', $jobSchedule->id)->lockForUpdate()->get();
            $selected = $rooms->whereIn('id', $roomIds);
            if ($selected->count() !== count($roomIds)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'room_ids' => 'Data ruangan job ini sudah berubah. Refresh halaman lalu ulangi.',
                ]);
            }

            $others = $rooms->whereNotIn('id', $roomIds)
                ->where('status', '!=', \App\Models\JobScheduleRoom::STATUS_CANCELLED);
            if ($others->isEmpty()) {
                return $jobSchedule;
            }

            // Item material tersimpan di job asal; memindahkan room-nya membuat stok/material lepas dari job.
            $names = $selected->pluck('room_name')->filter()->unique();
            $hasMaterial = \App\Models\MaterialIssueItem::whereIn('room_name', $names)
                ->whereHas('materialIssue.jobAssignMaterialIssues.jobAssignSchedule', fn ($q) => $q->where('job_schedule_id', $jobSchedule->id))
                ->exists();
            if ($hasMaterial) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'room_ids' => 'Material ruangan '.$names->implode(', ').' sudah dibuat. Unassign Material dulu, atau centang semua ruangan job ini.',
                ]);
            }

            $newJob = $this->splitRoomsIntoNewJob($jobSchedule, $roomIds);
            \App\Models\JobScheduleRoomAssignment::whereIn('job_schedule_room_id', $roomIds)
                ->where('job_schedule_id', $jobSchedule->id)
                ->update(['job_schedule_id' => $newJob->id]);

            return $newJob;
        });
    }

    /**
     * STUDY CASE B2: Bulk Update Room Assignments
     */
    public function bulkUpdateRoomAssignment(Request $request)
    {
        $request->validate([
            'room_ids' => 'required|array',
            // 'room_ids.*' => 'exists:job_schedule_rooms,id',
            'team_id' => 'required|exists:teams,id',
            'selected_display_count' => 'nullable|integer|min:1',
            'notes' => 'nullable|string|max:500'
        ]);

        try {
            DB::beginTransaction();

            $successCount = 0;
            $updatedJobs = [];
            $jobIdsToSync = collect();
            
            // PRE-VALIDATION: Check all jobs BEFORE making any changes
            foreach ($request->room_ids as $mixedId) {
                $jobSchedule = null;
                
                if (str_starts_with($mixedId, 'job_')) {
                    $jobId = substr($mixedId, 4);
                    $jobSchedule = JobSchedule::find($jobId);
                } else {
                    $jobScheduleRoom = \App\Models\JobScheduleRoom::find($mixedId);
                    if ($jobScheduleRoom) {
                        $jobSchedule = $jobScheduleRoom->jobSchedule;
                    }
                }
                
                if ($jobSchedule) {
                    $validation = $this->validateMakeAssignTeam($jobSchedule);
                    if ($validation !== true) {
                        DB::rollback();
                        return response()->json($validation, 422);
                    }
                }
            }

            // MOM FIX: PHYSICAL JOB SPLITTING
            // If the user only selected a subset of rooms from a JobSchedule, 
            // we physically CLONE the JobSchedule into a new row and move the selected rooms.
            // This guarantees the Mobile App API doesn't share global Job state.
            $jobsToSplit = [];
            $selectedRoomIds = [];
            
            foreach ($request->room_ids as $mixedId) {
                if (!str_starts_with($mixedId, 'job_')) {
                    $selectedRoomIds[] = (int) $mixedId;
                }
            }
            
            foreach ($selectedRoomIds as $roomId) {
                $room = \App\Models\JobScheduleRoom::find($roomId);
                if ($room && $room->job_schedule_id) {
                    $jobsToSplit[$room->job_schedule_id][] = $roomId;
                }
            }
            
            foreach ($jobsToSplit as $jobId => $assignedRoomIds) {
                $jobSchedule = JobSchedule::with('jobScheduleRooms')->find($jobId);
                if (!$jobSchedule) continue;
                
                $allRoomIds = $jobSchedule->jobScheduleRooms->pluck('id')->toArray();
                $unselectedRoomIds = array_diff($allRoomIds, $assignedRoomIds);
                
                // If NOT ALL rooms are selected, split the SELECTED rooms into a Clone!
                // The parent JobSchedule safely retains all history/assignments for unselected rooms.
                if (!empty($unselectedRoomIds)) {
                    
                    $this->splitRoomsIntoNewJob($jobSchedule, $assignedRoomIds);
                }
            }

            foreach ($request->room_ids as $mixedId) {
                // 1. Handle Legacy Job Assignment (Prefix 'job_')
                if (str_starts_with($mixedId, 'job_')) {
                    $jobId = substr($mixedId, 4);
                    $jobSchedule = JobSchedule::find($jobId);
                    
                    if (!$jobSchedule) continue;
                    
                    // Logic mirrored from assignToTeam, but reactivate an older cancelled assignment
                    // instead of inserting a duplicate (job_schedule_id + team_id is unique).
                    $jobAssignSchedule = \App\Models\JobAssignSchedule::withTrashed()
                        ->where('job_schedule_id', $jobSchedule->id)
                        ->where('team_id', $request->team_id)
                        ->first();

                    if ($jobAssignSchedule) {
                        if ($jobAssignSchedule->trashed()) {
                            $jobAssignSchedule->restore();
                        }

                        $jobAssignSchedule->update([
                            'assigned_by' => Auth::id(),
                            'assigned_date' => now()->toDateString(),
                            'status' => 'assigned',
                            'notes' => trim(($jobAssignSchedule->notes ? $jobAssignSchedule->notes . "\n" : '') . '[REASSIGNED] Team assigned again after unassign.'),
                            'updated_by' => Auth::id(),
                        ]);
                    } else {
                        $jobAssignSchedule = \App\Models\JobAssignSchedule::create([
                            'job_schedule_id' => $jobSchedule->id,
                            'team_id' => $request->team_id,
                            'assigned_by' => Auth::id(),
                            'assigned_date' => now()->toDateString(),
                            'status' => 'assigned',
                            'created_by' => Auth::id(),
                            'updated_by' => Auth::id()
                        ]);
                    }

                    $this->cancelOtherActiveTeamAssignments($jobSchedule, (int) $request->team_id);
                    
                    if (in_array($jobSchedule->status, ['new_job', 'scheduled', 'assign_material', 'barang_siap_diambil', 'barang_dipersiapkan'])) {
                        $jobSchedule->update([
                            'status' => 'assign_team',
                            'updated_by' => Auth::id()
                        ]);
                    }

                    $this->ensureAssignedJobNumber($jobSchedule, (int) $request->team_id);

                    // NEW VALIDATION: Check if we can assign team
                    // Note: We check AFTER creation because we need the Job object, but ideally we check before.
                    // For legacy jobs, they might not have external dependencies so we check if strict validation is needed.
                    $validation = $this->validateMakeAssignTeam($jobSchedule);
                    if ($validation !== true) {
                        DB::rollback();
                        return response()->json($validation, 422);
                    }
                    
                    // REMOVED: Decoupled per user request. Use 'Material Assign' action instead.
                    // $this->autoCreateMaterialIssue($jobAssignSchedule);
                    
                    $successCount++;
                    $jobIdsToSync->push($jobSchedule->id);
                    continue; 
                }

                // 2. Handle Room Assignment (Standard ID)
                $roomId = $mixedId;

                // Find job schedule room
                $jobScheduleRoom = \App\Models\JobScheduleRoom::find($roomId);
                if (!$jobScheduleRoom) continue;

                $jobSchedule = $jobScheduleRoom->jobSchedule;
                if (!$jobSchedule) continue;

                // Check if job schedule status allows editing
                // MOM: Whitelist advanced statuses to allow re-assignment
                $allowTeamsStatuses = ['assign_team', 'new_job', 'scheduled', 'barang_siap_diambil', 'barang_diambil', 'assign_material', 'barang_dipersiapkan', 'in_progress', 'teknisi_tiba_dilokasi', 'meninggalkan_lokasi', 'suspend', 'dpf'];
                if (!in_array($jobSchedule->status, $allowTeamsStatuses)) {
                    continue;
                }

                // Logic from updateRoomAssignment
                $roomAssignment = \App\Models\JobScheduleRoomAssignment::withTrashed()
                    ->where('job_schedule_id', $jobSchedule->id)
                    ->where('job_schedule_room_id', $jobScheduleRoom->id)
                    ->first();

                if ($roomAssignment) {
                    if ($roomAssignment->trashed()) $roomAssignment->restore();
                    
                    $roomAssignment->update([
                        'job_advice_room_id' => $jobScheduleRoom->job_advice_room_id,
                        'team_id' => $request->team_id,
                        'is_custom' => true,
                        'job_assign_schedule_id' => null,
                        'assigned_by' => Auth::id(),
                        'assigned_date' => now()->toDateString(),
                        'status' => 'assigned',
                        'notes' => $request->notes ?? 'Custom bulk room assignment',
                        'updated_by' => Auth::id(),
                    ]);
                } else {
                    $roomAssignment = \App\Models\JobScheduleRoomAssignment::create([
                        'job_schedule_id' => $jobSchedule->id,
                        'job_schedule_room_id' => $jobScheduleRoom->id,
                        'job_advice_room_id' => $jobScheduleRoom->job_advice_room_id,
                        'team_id' => $request->team_id,
                        'is_custom' => true,
                        'job_assign_schedule_id' => null,
                        'assigned_by' => Auth::id(),
                        'assigned_date' => now()->toDateString(),
                        'status' => 'assigned',
                        'notes' => $request->notes ?? 'Custom bulk room assignment',
                        'created_by' => Auth::id(),
                        'updated_by' => Auth::id(),
                    ]);
                }

                $successCount++;
                $updatedJobs[$jobSchedule->id] = $jobSchedule;
            }

            // Cleanup old assignments and activate jobs
            foreach ($updatedJobs as $jobId => $job) {
                $this->cleanupOldTeamAssignment($job, $request->team_id);
                $activationResult = $this->activateJobFromRoomAssignment($job, $request->team_id);
                
                // Check if activation returned validation error
                if ($activationResult !== true && is_array($activationResult)) {
                    DB::rollback();
                    return response()->json($activationResult, 422);
                }
            }

            DB::commit();

            // MOM: Bidirectional Sync - Update related Inventory Issuing records
            try {
                $jobIds = array_keys($updatedJobs);
                if (!empty($jobIds)) {
                    $service = new \App\Services\Warehouse\InventoryIssuingService();
                    $service->syncTeamFromJobSchedule($jobIds, $request->team_id);
                }

                $legacyJobIds = $jobIdsToSync->unique()->diff($jobIds)->values()->all();
                foreach ($legacyJobIds as $legacyJobId) {
                    $this->syncTeamToInventoryIssuing($legacyJobId, $request->team_id);
                }
            } catch (\Exception $e) {
                \Log::error("Bidirectional Sync Error (Bulk): " . $e->getMessage());
            }

            $displaySuccessCount = (int) ($request->input('selected_display_count') ?: $successCount);

            return response()->json([
                'status' => 'success',
                'message' => "Successfully updated assignment for {$displaySuccessCount} room(s).",
                'processed_room_count' => $successCount,
                'display_room_count' => $displaySuccessCount,
                'success' => true
            ]);

        } catch (\Exception $e) {
            DB::rollback();
            \Log::error("❌ Failed to bulk update room assignments: " . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to bulk update room assignments: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * STUDY CASE B2: Update per-room assignment (custom assignment override)
     */
    public function updateRoomAssignment(Request $request, JobSchedule $jobSchedule, $roomId)
    {
        $request->validate([
            'team_id' => 'required|exists:teams,id',
            'notes' => 'nullable|string|max:500'
        ]);

        // Check if job schedule status allows editing
        // MOM: Whitelist advanced statuses to allow re-assignment
        $allowTeamsStatuses = ['assign_team', 'new_job', 'scheduled', 'barang_siap_diambil', 'barang_diambil', 'assign_material', 'barang_dipersiapkan', 'in_progress', 'teknisi_tiba_dilokasi', 'meninggalkan_lokasi', 'suspend', 'dpf'];
        if (!in_array($jobSchedule->status, $allowTeamsStatuses)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Room assignment cannot be edited for this status.'
            ], 422);
        }

        try {
            DB::beginTransaction();

            // Find job schedule room
            $jobScheduleRoom = \App\Models\JobScheduleRoom::where('job_schedule_id', $jobSchedule->id)
                ->where('id', $roomId)
                ->firstOrFail();

            // Find existing room assignment (may have been created by global assignment)
            // Use withTrashed to handle soft deleted records
            $roomAssignment = \App\Models\JobScheduleRoomAssignment::withTrashed()
                ->where('job_schedule_id', $jobSchedule->id)
                ->where('job_schedule_room_id', $jobScheduleRoom->id)
                ->first();

            if ($roomAssignment) {
                // If soft deleted, restore it first
                if ($roomAssignment->trashed()) {
                    $roomAssignment->restore();
                }
                
                // Update existing assignment (convert from global to custom if needed)
                $roomAssignment->update([
                    'job_advice_room_id' => $jobScheduleRoom->job_advice_room_id,
                    'team_id' => $request->team_id,
                    'is_custom' => true, // Mark as custom assignment (override global)
                    'job_assign_schedule_id' => null, // Remove link to global assignment
                    'assigned_by' => Auth::id(),
                    'assigned_date' => now()->toDateString(),
                    'status' => 'assigned',
                    'notes' => $request->notes ?? 'Custom room assignment',
                    'updated_by' => Auth::id(),
                ]);
            } else {
                // Create new assignment (if no global assignment exists)
                $roomAssignment = \App\Models\JobScheduleRoomAssignment::create([
                    'job_schedule_id' => $jobSchedule->id,
                    'job_schedule_room_id' => $jobScheduleRoom->id,
                    'job_advice_room_id' => $jobScheduleRoom->job_advice_room_id,
                    'team_id' => $request->team_id,
                    'is_custom' => true, // Mark as custom assignment
                    'job_assign_schedule_id' => null, // No link to global assignment
                    'assigned_by' => Auth::id(),
                    'assigned_date' => now()->toDateString(),
                    'status' => 'assigned',
                    'notes' => $request->notes ?? 'Custom room assignment',
                    'created_by' => Auth::id(),
                    'updated_by' => Auth::id(),
                ]);
            }

            // MOM: After reassigning room, check if old team has no remaining rooms
            // If so, cancel their JobAssignSchedule so they lose job in mobile app
            $this->cleanupOldTeamAssignment($jobSchedule, $request->team_id);

            // Activate job (generate number, update status, create material issue)
            $this->activateJobFromRoomAssignment($jobSchedule, $request->team_id);

            DB::commit();

            \Log::info("✅ STUDY CASE B2: Updated custom room assignment for Room {$jobScheduleRoom->room_name} in JobSchedule {$jobSchedule->job_number}");

            return response()->json([
                'status' => 'success',
                'message' => 'Room assignment updated successfully.',
                'data' => $roomAssignment->load(['team', 'assignedBy'])
            ]);

        } catch (\Exception $e) {
            DB::rollback();
            \Log::error("❌ STUDY CASE B2: Failed to update room assignment: " . $e->getMessage());
            
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update room assignment: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * STUDY CASE B2: Remove custom room assignment (revert to global)
     */
    public function removeRoomAssignment(Request $request, JobSchedule $jobSchedule, $roomId)
    {
        // Check if job schedule status allows editing (only if status = assign_team)
        if ($jobSchedule->status !== 'assign_team') {
            return response()->json([
                'status' => 'error',
                'message' => 'Room assignment can only be edited when job schedule status is "assign_team".'
            ], 422);
        }

        try {
            DB::beginTransaction();

            // Find job schedule room
            $jobScheduleRoom = \App\Models\JobScheduleRoom::where('job_schedule_id', $jobSchedule->id)
                ->where('id', $roomId)
                ->firstOrFail();

            // Delete custom assignment (will revert to global assignment)
            $deleted = \App\Models\JobScheduleRoomAssignment::where('job_schedule_id', $jobSchedule->id)
                ->where('job_schedule_room_id', $jobScheduleRoom->id)
                ->where('is_custom', true)
                ->delete();

            DB::commit();

            \Log::info("✅ STUDY CASE B2: Removed custom room assignment for Room {$jobScheduleRoom->room_name} in JobSchedule {$jobSchedule->job_number}");

            return response()->json([
                'status' => 'success',
                'message' => 'Custom room assignment removed. Room will use global assignment.',
            ]);

        } catch (\Exception $e) {
            DB::rollback();
            \Log::error("❌ STUDY CASE B2: Failed to remove room assignment: " . $e->getMessage());
            
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to remove room assignment: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * MOM13: Generate BA Number
     * Format: BranchCode-BA/YY-MM/NNNN
     * BA = Berita Acara
     */
    private function generateBANumber(JobSchedule $jobSchedule)
    {
        return JobSchedule::resolveBaNumberForGroup($jobSchedule);
    }

    /**
     * MOM: Cleanup old team JobAssignSchedule when room is reassigned
     * 
     * When a room is reassigned to a new team, check if the old team
     * still has any remaining room assignments. If not, cancel their
     * JobAssignSchedule so they lose the job in mobile app.
     * 
     * @param JobSchedule $jobSchedule
     * @param int $newTeamId The team ID that was just assigned
     */
    private function cleanupOldTeamAssignment(JobSchedule $jobSchedule, int $newTeamId)
    {
        // Get all current room assignments for this job
        $roomAssignments = \App\Models\JobScheduleRoomAssignment::where('job_schedule_id', $jobSchedule->id)
            ->whereNull('deleted_at')
            ->get();
        
        // Get unique team IDs currently assigned to rooms
        $activeTeamIds = $roomAssignments->pluck('team_id')->filter()->unique()->toArray();
        
        // Get all JobAssignSchedule records for this job
        $jobAssignSchedules = \App\Models\JobAssignSchedule::where('job_schedule_id', $jobSchedule->id)
            ->where('status', '!=', 'cancelled')
            ->whereNull('deleted_at')
            ->get();
        
        foreach ($jobAssignSchedules as $assignSchedule) {
            // If this team is no longer assigned to any room, cancel their assignment
            if (!in_array($assignSchedule->team_id, $activeTeamIds)) {
                $assignSchedule->update([
                    'status' => 'cancelled',
                    'notes' => ($assignSchedule->notes ?? '') . "\n[CANCELLED] Team reassigned - no remaining rooms assigned to this team",
                    'updated_by' => Auth::id()
                ]);
                
                \Log::info("📱 MOM: Old team {$assignSchedule->team_id} assignment cancelled for Job {$jobSchedule->job_number} - no remaining rooms");
            }
        }
        
        // Check if new team already has JobAssignSchedule, if not create one
        $newTeamAssignment = \App\Models\JobAssignSchedule::withTrashed()
            ->where('job_schedule_id', $jobSchedule->id)
            ->where('team_id', $newTeamId)
            ->first();
        
        if (!$newTeamAssignment) {
            // Create new JobAssignSchedule for the new team so they see job in mobile app
            \App\Models\JobAssignSchedule::create([
                'job_schedule_id' => $jobSchedule->id,
                'team_id' => $newTeamId,
                'assigned_date' => now()->toDateString(),
                'status' => 'assigned',
                'notes' => 'Auto-created from room reassignment',
                'created_by' => Auth::id(),
                'updated_by' => Auth::id()
            ]);
            
        } elseif ($newTeamAssignment->trashed() || $newTeamAssignment->status === 'cancelled') {
            // Reactivate if previously cancelled
            if ($newTeamAssignment->trashed()) {
                $newTeamAssignment->restore();
            }

            $newTeamAssignment->update([
                'status' => 'assigned',
                'notes' => ($newTeamAssignment->notes ?? '') . "\n[REACTIVATED] Team reassigned to this job",
                'updated_by' => Auth::id()
            ]);
            
        }
    }
    private function generateTransactionCode(JobSchedule $jobSchedule, $typeCode)
    {
        $branchCode = 'JKT'; // Default branch code matching generateBANumber
        $yearMonth = date('y-m');
        $prefix = "{$branchCode}-{$typeCode}/{$yearMonth}";
        
        $count = JobSchedule::withTrashed()
            ->where('job_reference_number', 'like', "{$prefix}/%")
            ->count();
            
        $sequence = str_pad($count + 1, 4, '0', STR_PAD_LEFT);
        
        return "{$prefix}/{$sequence}";
    }

    /**
     * Assign team to job schedule and auto-create material issue
     * 
     * Flow:
     * 1. Create JobAssignSchedule
     * 2. Update job schedule status to "assigned team"
     * 3. Auto-create Material Issue items from JobAdvice materials
     * 
     * @param Request $request
     * @param JobSchedule $jobSchedule
     * @return \Illuminate\Http\JsonResponse
     */
    public function assignToTeam(Request $request, JobSchedule $jobSchedule)
    {
        try {
            $request->validate([
                'team_id' => 'required|exists:teams,id'
            ]);

            DB::beginTransaction();


            // 1. & 2. Validation: Use shared validation method
            $validation = $this->validateMakeAssignTeam($jobSchedule);
            if ($validation !== true) {
                return response()->json($validation, 422);
            }

            // REFACTORED: Use shared validation method
            $validation = $this->validateMakeAssignTeam($jobSchedule);
            if ($validation !== true) {
                return response()->json($validation, 422);
            }

            // 3. Create or reactivate JobAssignSchedule.
            // Reassigning the same team after unassign must not violate the unique job/team key.
            $jobAssignSchedule = \App\Models\JobAssignSchedule::withTrashed()
                ->where('job_schedule_id', $jobSchedule->id)
                ->where('team_id', $request->team_id)
                ->first();

            if ($jobAssignSchedule) {
                if ($jobAssignSchedule->trashed()) {
                    $jobAssignSchedule->restore();
                }

                $jobAssignSchedule->update([
                    'assigned_by' => Auth::id(),
                    'assigned_date' => now()->toDateString(),
                    'status' => 'assigned',
                    'notes' => trim(($jobAssignSchedule->notes ? $jobAssignSchedule->notes . "\n" : '') . '[REASSIGNED] Team assigned again after unassign.'),
                    'updated_by' => Auth::id(),
                ]);
            } else {
                $jobAssignSchedule = \App\Models\JobAssignSchedule::create([
                    'job_schedule_id' => $jobSchedule->id,
                    'team_id' => $request->team_id,
                    'assigned_by' => Auth::id(),
                    'assigned_date' => now()->toDateString(),
                    'status' => 'assigned',
                    'created_by' => Auth::id(),
                    'updated_by' => Auth::id()
                ]);
            }

            $this->cancelOtherActiveTeamAssignments($jobSchedule, (int) $request->team_id);

            \Log::info('JobAssignSchedule created', [
                'id' => $jobAssignSchedule->id,
                'job_schedule_id' => $jobSchedule->id,
                'team_id' => $request->team_id
            ]);

            // 2. Update job schedule status
            $jobSchedule->update([
                'status' => 'assign_team',
                'updated_by' => Auth::id()
            ]);

            // 3. Auto-create Material Issue from JobAdvice materials
            // REMOVED: Decoupled per user request. Use 'Material Assign' action instead.
            // $this->autoCreateMaterialIssue($jobAssignSchedule);

            DB::commit();

            // 4. Sync Team to Inventory Issuing (in case re-assigned)
            $this->syncTeamToInventoryIssuing($jobSchedule->id, $request->team_id);

            return response()->json([
                'status' => 'success',
                'message' => 'Team assigned successfully and material issue created',
                'data' => $jobAssignSchedule->load('team')
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Error assigning team to job schedule: ' . $e->getMessage(), [
                'job_schedule_id' => $jobSchedule->id,
                'team_id' => $request->team_id ?? null,
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to assign team: ' . $e->getMessage()
            ], 500);
        }
    }

    private function cancelOtherActiveTeamAssignments(JobSchedule $jobSchedule, int $activeTeamId): void
    {
        $assignments = \App\Models\JobAssignSchedule::where('job_schedule_id', $jobSchedule->id)
            ->where(function ($query) use ($activeTeamId) {
                $query->whereNull('team_id')
                    ->orWhere('team_id', '!=', $activeTeamId);
            })
            ->where('status', '!=', 'cancelled')
            ->whereNull('deleted_at')
            ->get();

        foreach ($assignments as $assignment) {
            $assignment->update([
                'status' => 'cancelled',
                'notes' => trim(($assignment->notes ? $assignment->notes . "\n" : '') . '[CANCELLED] Replaced by team reassignment.'),
                'updated_by' => Auth::id(),
            ]);
        }
    }

    /**
     * Auto-create Material Issue header and items from JobAdvice materials
     * 
     * Materials are sourced from JobAdviceRoom -> rentalProduct -> rentalDetails
     * 
     * @param \App\Models\JobAssignSchedule $jobAssignSchedule
     * @param array $specificRoomIds Optional array of JobAdviceRoom IDs to filter which rooms to process
     * @return void
     */
    /**
     * Apakah baris material ini sudah ada di material issue (idempotensi Material Assign).
     *
     * Catatan baris kini memuat RoomID (Pak Hengky 7 Des 2026: material/aroma per ruangan, nama
     * ruangan bisa kembar di lantai berbeda). Baris lama tanpa RoomID dipakai untuk SATU ruangan
     * saja lalu ditandai ruangannya; ruangan kembar berikutnya dibuatkan baris sendiri, sehingga
     * dua "Lift P2" (UPPER GROUND & LANTAI 1) tidak lagi tergabung jadi satu baris.
     *
     * @param  array<int, int>  $claimedLegacyItemIds  baris lama yang sudah dipakai di putaran ini
     */
    protected function claimExistingMaterialIssueItem(int $materialIssueId, int $jobAssignScheduleId, array $material, array &$claimedLegacyItemIds): bool
    {
        $base = fn () => \App\Models\MaterialIssueItem::where('material_issue_id', $materialIssueId)
            ->where('job_assign_schedule_id', $jobAssignScheduleId)
            // Baris aroma kosong cocok dengan baris yang sama walau materialnya sudah dipilih.
            ->when($material['product'], fn ($q, $product) => $q->where('product_id', $product->id))
            ->where('room_name', $material['room_name']);

        if ($base()->where('notes', $material['notes'])->exists()) {
            return true;
        }

        $legacyNotes = \App\Models\MaterialIssueItem::withoutRoomRef($material['notes']);
        if ($legacyNotes === $material['notes']) {
            return false;
        }

        $legacyItem = $base()
            ->where('notes', $legacyNotes)
            ->whereNotIn('id', $claimedLegacyItemIds ?: [0])
            ->orderBy('id')
            ->first();
        if (! $legacyItem) {
            return false;
        }

        $claimedLegacyItemIds[] = $legacyItem->id;
        $legacyItem->update(['notes' => $material['notes']]);

        return true;
    }

    protected function autoCreateMaterialIssue($jobAssignSchedule, $specificRoomIds = [])
    {
        $jobSchedule = $jobAssignSchedule->jobSchedule;
        $jobAdvice = $jobSchedule->jobAdvice;

        // QA 23 Nov: material list rental hasil seed/import dihubungkan dulu (MOM 18 Nov p7).
        app(\App\Services\Warehouse\RentalDetailMaterialSync::class)->ensureLinkedForJobAdvice($jobAdvice?->id);
        
        // MOM: Check if material issue already exists for this assignment (idempotency)
        // If it is still editable, continue below and fill any missing rental components.
        $existingLinkedMaterialIssue = null;
        $existingLink = \App\Models\JobAssignMaterialIssue::where('job_assign_schedule_id', $jobAssignSchedule->id)->first();
        if ($existingLink) {
            $existingLinkedMaterialIssue = $existingLink->materialIssue;
            if (!$existingLinkedMaterialIssue || !in_array($existingLinkedMaterialIssue->status, ['pending', 'draft', 'approved'], true)) {
                return;
            }
        }

        if (!$jobAdvice) {
            \Log::warning('Cannot create material issue: JobAdvice not found', [
                'job_schedule_id' => $jobSchedule->id
            ]);
            return;
        }

        // MOM: Determine filtering criteria based on job type mapping
        // Rule Skip: Remove (RV/RF) jobs do NOT need any materials
        // 1. All Materials: IF (install_free), EXTRA, COMPLAIN (NR), TRIAL, CHANGE
        // 2. Units Only: IR (install)
        // 3. Non-Units Only: CSR (service / maintenance)
        $jobType = strtolower($jobSchedule->type ?? '');

        if (in_array($jobType, ['remove', 'remove_free', 'removal'])) {
            return;
        }

        if ($this->jobScheduleSkipsMaterialAssignment($jobSchedule)) {
            return;
        }
        
        // FIX: 'change' should generate ALL materials (Unit + Aroma + Cleaner etc), NOT just unit
        // So we remove 'change' from isUnitOnly and ensure it triggers isAllMaterials
        $isUnitOnly = in_array($jobType, ['install']); // Removed 'change'
        $isNonUnitOnly = (in_array($jobType, ['service', 'service_first', 'service_routine', 'maintenance']) || stripos($jobType, 'service') !== false);
        $isAllMaterials = in_array($jobType, ['install_free', 'extra', 'complain', 'trial', 'change']); // Added 'change'
        
        // Default to ALL if not explicitly matched
        if (!$isUnitOnly && !$isNonUnitOnly && !$isAllMaterials) {
            $isAllMaterials = true; 
        }

        // MOM: Get specific JobScheduleRooms for this schedule (instead of all JobAdvice rooms)
        $jobScheduleRooms = $jobSchedule->jobScheduleRooms;

        // FILTER: If specific room IDs provided, filter to only those JobScheduleRoom IDs (or linked JobAdviceRoom IDs)
        // FILTER: If specific room IDs provided, filter to only those JobScheduleRoom IDs (or linked JobAdviceRoom IDs)
        // MOM FIX: Also handle "job_{id}" which means "Include All Rooms for this Job" (Legacy/Job Level Selection)
        if (!empty($specificRoomIds)) {
            $includeAllForThisJob = false;
            foreach ($specificRoomIds as $sId) {
                if ($sId === 'job_' . $jobSchedule->id) {
                    $includeAllForThisJob = true;
                    break;
                }
            }

            if (!$includeAllForThisJob) {
                $jobScheduleRooms = $jobScheduleRooms->filter(function($jobScheduleRoom) use ($specificRoomIds) {
                    // 1. Direct match with JobScheduleRoom ID
                    if (in_array($jobScheduleRoom->id, $specificRoomIds)) {
                        return true;
                    }
    
                    // 2. Legacy/Fallback: Check linked JobAdviceRooms (in case Advice Room IDs were passed)
                    $linkedJobAdviceRooms = $jobScheduleRoom->jobAdviceRooms;
                    
                    // Fallback to single relationship if no pivot entries
                    if ($linkedJobAdviceRooms->isEmpty() && $jobScheduleRoom->jobAdviceRoom) {
                        $linkedJobAdviceRooms = collect([$jobScheduleRoom->jobAdviceRoom]);
                    }
                    
                    foreach ($linkedJobAdviceRooms as $jar) {
                        if (in_array($jar->id, $specificRoomIds)) {
                            return true;
                        }
                    }
                    return false;
                });
            } else {
            }
        }

        // Tim 4 Des 2026: room yang di-SUSPEND (pada tanggal job) atau di-HOLD Ganti Rental tidak
        // dibuatkan material, walau room lain di job yang sama tetap diproses.
        if ($jobScheduleRooms->isNotEmpty()) {
            $jobScheduleRooms = $jobScheduleRooms
                ->reject(fn ($jobScheduleRoom) => $this->isMaterialAssignRoomLocked($jobScheduleRoom, $jobSchedule))
                ->values();

            if ($jobScheduleRooms->isEmpty()) {
                return;
            }
        }

        // MOM FIX: Handle Legacy Jobs (No JobScheduleRooms)
        // If jobScheduleRooms is empty, but we have JobAdvice, we should try to process based on JobAdviceRooms directly?
        // Or create a Virtual Context?
        // Current architecture relies on JobScheduleRoom for mapping.
        // If JobScheduleRoom is missing, it means the migration was incomplete or data is old.
        // However, we can try to use JobAdviceRooms directly as a fallback source for materials.
        
        $useFallback = false;
        $fallbackRooms = collect([]);

        if ($jobScheduleRooms->isEmpty()) {
            
            if ($jobAdvice && $jobAdvice->rooms) {
                 // Check if we need to filter these too
                 if (!empty($specificRoomIds) && !$includeAllForThisJob) {
                     $fallbackRooms = $jobAdvice->rooms->filter(function($room) use ($specificRoomIds) {
                         return in_array($room->id, $specificRoomIds);
                     });
                 } else {
                     $fallbackRooms = $jobAdvice->rooms;
                 }
                 $useFallback = true;
            }
            
            if ($fallbackRooms->isEmpty()) {
                return;
            }
        }

        // Collect all materials first
        $allMaterials = [];
        // QA 15 Des 2026 (ADS-AG/26-10/0107, 130 ruangan): detail rental dimuat sekali per rental.
        // Dulu dimuat ulang tiap ruangan (~6 MB per kali, Material List ikut) sampai memori 512 MB habis.
        $loadedRentals = [];
        
        // Define items to process: either JobScheduleRooms or Fallback Rooms
        $itemsToProcess = $useFallback ? $fallbackRooms : $jobScheduleRooms;

        foreach ($itemsToProcess as $item) {
            $linkedJobAdviceRooms = collect([]);
            
            if ($useFallback) {
                // $item is a JobAdviceRoom directly
                $linkedJobAdviceRooms = collect([$item]);
                $roomName = $item->room_name;
                $roomId = $item->id;
                $sourceType = 'JobAdviceRoom';
            } else {
                // $item is a JobScheduleRoom
                $jobScheduleRoom = $item;
                $roomName = $jobScheduleRoom->room_name;
                $roomId = $jobScheduleRoom->id;
                $sourceType = 'JobScheduleRoom';

                // FIX: Get ALL linked JobAdviceRooms (one per rental unit in the room)
                // Use the hasManyThrough relationship (jobAdviceRooms) defined in JobScheduleRoom model
                $linkedJobAdviceRooms = $jobScheduleRoom->jobAdviceRooms;
                
                // Fallback: Use the single relationship if no pivot entries found (legacy support)
                if ($linkedJobAdviceRooms->isEmpty() && $jobScheduleRoom->jobAdviceRoom) {
                    $linkedJobAdviceRooms = collect([$jobScheduleRoom->jobAdviceRoom]);
                }
            }

            foreach ($linkedJobAdviceRooms as $jobAdviceRoom) {
                if (!$jobAdviceRoom) continue;

            // Get rental product (MasterRental) from JobAdviceRoom
            $rentalProduct = $jobAdviceRoom->rentalProduct;

            if (!$rentalProduct) {
                continue;
            }

            // QA "1 Rental banyak Qty": material/unit must scale with the rental qty.
            // JobAdviceRoom.operational_quantity = quantity + qty_free (physical units to install).
            // Multiply BOM/kemasan by this so downstream (Material Assign target, Inventory
            // Issuing qty, Job Schedule material, Inventory Receiving, mobile checklist) all
            // reflect the true quantity. Legacy single-qty rentals resolve to 1 (no-op).
            //
            // The floor of 1 is deliberate: presence of a rental line in the Job Advice IS the
            // operational decision to service it, so material must be issued even when the
            // contract row says qty 0. ~1000 legacy contract_rentals carry quantity=0 AND
            // qty_free=0 (Catalyst import artifacts that bypassed the app's own validation,
            // which rejects both-zero) — honouring that 0 literally silently generates no
            // material at all for those rooms. Do not "fix" this back to max(0, ...).
            $rentalQtyMultiplier = max(1, (int) round((float) ($jobAdviceRoom->operational_quantity ?? 1)));

            // Load rentalDetails (materials/products). Material Issue must mirror
            // these rows exactly; do not append components from quotation/BOM.
            if (isset($loadedRentals[$rentalProduct->id])) {
                $rentalProduct = $loadedRentals[$rentalProduct->id];
            } else {
                $rentalProduct->load([
                    'rentalDetails.productCategory',
                    'rentalDetails.productType',
                    'rentalDetails.masterProduct.productCategory',
                    'rentalDetails.masterProduct.productType',
                    'rentalDetails.allowedProducts.productCategory',
                    'rentalDetails.allowedProducts.productType',
                ]);
                $loadedRentals[$rentalProduct->id] = $rentalProduct;
            }
            
            // Prepare for aroma substitution
            $jobAdviceRoom->load('contractRoom.contract.quotation.quotationRooms.aromaProduct', 'quotationRoom.aromaProduct');
            
            // Try to get aroma from ContractRoom first (via original QuotationRoom), fallback to QuotationRoom (direct aromaProduct)
            $aromaProduct = null;
            $sourceType = null;
            
            // QuotationRoom::resolveAromaProduct() is used instead of the aromaProduct
            // relation directly: the FK is empty on nearly every room (only the
            // `aroma_variant` label is stored), and reading the FK alone silently drops
            // the room's scent and issues the rental BOM's default aroma instead.
            if ($jobAdviceRoom->contractRoom) {
                // For contract rooms, we need to find the aroma from the original quotation room
                $contract = $jobAdviceRoom->contractRoom->contract;
                if ($contract && $contract->quotation) {
                    $matchingQuotationRoom = $contract->quotation->quotationRooms
                        ->where('room_id', $jobAdviceRoom->contractRoom->room_id)
                        ->first();

                    if ($matchingQuotationRoom) {
                        // Aroma Switching: aroma ikut periode mulai (AromaChange::scheduledAromaProductFor).
                        $aromaProduct = $matchingQuotationRoom->resolveAromaProductForSchedule(
                            $jobAssignSchedule->jobSchedule ?? null,
                            $contract->id,
                            $jobAdviceRoom->contractRoom->room_id
                        );
                        $sourceType = $aromaProduct ? 'ContractRoom->QuotationRoom->AromaProduct' : null;
                    }
                }
            }

            // Not an elseif: a JA room can carry both links, and the contract-side lookup
            // fails whenever the contract's quotation has no matching room_id.
            if (!$aromaProduct && $jobAdviceRoom->quotationRoom) {
                $aromaProduct = $jobAdviceRoom->quotationRoom->resolveAromaProductForSchedule(
                    $jobAssignSchedule->jobSchedule ?? null,
                    null,
                    $jobAdviceRoom->contractRoom?->room_id
                );
                $sourceType = $aromaProduct ? 'QuotationRoom->AromaProduct' : null;
            }

            $hasSubstitutedAroma = false;

            if ($rentalProduct->rentalDetails && $rentalProduct->rentalDetails->isNotEmpty()) {
                // XFreqService interval: for recurring service jobs, only include a material
                // on the services where it is due (every Nth service, per
                // rental_details.service_frequency_multiplier). No-op unless the rental
                // actually has XFreqService configured (see JobSchedule::serviceIntervalFilteringActive).
                $serviceIntervalActive = $jobSchedule->serviceIntervalFilteringActive($rentalProduct->rentalDetails);
                $serviceSequenceNumber = $serviceIntervalActive ? $jobSchedule->getServiceSequenceNumber() : null;

                foreach ($rentalProduct->rentalDetails as $detail) {
                    if ($serviceIntervalActive && !$detail->isDueAtServiceSequence($serviceSequenceNumber)) {
                        continue;
                    }

                    // Hengky 14 Des 2026 18.34 (JKT-NR/26-12/0001): Complain dengan material hanya keluar
                    // consumable; komponen Frequency 0x (diffuser/unit permanen) tidak ikut.
                    if ($jobType === 'complain' && (int) ($detail->service_frequency_multiplier ?? -1) === 0) {
                        continue;
                    }

                    $product = $this->resolvePreferredRentalDetailProduct($detail, $rentalProduct, $detail->masterProduct);
                    $isAromaType = $this->isAromaRentalDetail($detail, $product);

                    // Pak Hengky 12 Des 2026: aroma MA = aroma SQ, lalu default rental. Skor Material
                    // List bisa memilih aroma lain ("ADS 100" cocok ke "Lemon Squash 100 ml"). Keduanya
                    // kosong = aroma kosong di MA.
                    if ($isAromaType && !$aromaProduct) {
                        $product = $detail->masterProduct;
                    }

                    if (!$product && $isAromaType && $aromaProduct) {
                        $product = $aromaProduct;
                        $hasSubstitutedAroma = true;
                    }

                    // Pak Hengky 14 Des 2026: slot aroma itu tetap tampil di MA dengan material
                    // kosong (wajib dipilih sebelum Submit Issue), bukan dibuang.
                    if (!$product && $isAromaType && !$aromaProduct
                        && !($isUnitOnly && (int) ($detail->service_frequency_multiplier ?? -1) !== 0)) {
                        $notesText = "Room: {$jobAdviceRoom->room_name}, Rental: " . ($rentalProduct->rental_name ?? '-') . ", RentalDetailID: {$detail->id}";
                        $roomRefId = (int) ($jobAdviceRoom->contractRoom?->room_id ?: $jobAdviceRoom->quotationRoom?->room_id ?: 0);
                        if ($roomRefId > 0) {
                            $notesText .= \App\Models\MaterialIssueItem::roomRefNote($roomRefId);
                        }
                        $allMaterials[] = [
                            'product' => null,
                            'quantity' => ($detail->quantity ?? 1) * $rentalQtyMultiplier,
                            'room_name' => $jobAdviceRoom->room_name,
                            'notes' => $notesText,
                            'component_id' => $detail->id,
                            'bom_quantity' => 0,
                        ];
                        continue;
                    }

                    if ($product) {

                        // MOM: Unit marker comes from product_categories.is_unit.
                        $isUnitProduct = $this->isUnitProductByCategory($product);

                        // A multiplier of 0 means "due once, at install only" (see
                        // RentalDetail::isDueAtServiceSequence) regardless of whether the
                        // material is a physical unit or a consumable/spare-part. Without this
                        // exemption, a non-unit item with multiplier 0 (e.g. a spare-part filter
                        // meant to ship once with the install) passes the sequence check above
                        // but is then silently dropped by the is_unit filter below on every job,
                        // since it's only ever "due" on the one job type (install) that filter
                        // excludes it from. Mirrors the exemption in
                        // JobAssignScheduleController::autoCreateMaterialIssuesFromRental().
                        $isPermanentNonUnitDueAtInstall = $isUnitOnly
                            && (int) ($detail->service_frequency_multiplier ?? -1) === 0;

                        if ($isUnitOnly && !$isUnitProduct && !$isPermanentNonUnitDueAtInstall) {
                            continue;
                        }

                        if ($isNonUnitOnly && $isUnitProduct) {
                            continue;
                        }

                        // Substitution Logic
                        if ($isAromaType && $aromaProduct) {
                             $product = $aromaProduct; // Swap to quotation aroma
                             $hasSubstitutedAroma = true;
                        }

                        // Build notes in format expected by view: "Room: X, Rental: Y, ComponentID: Z"
                        $rentalName = $rentalProduct->rental_name ?? '-';
                        // Keep original component ID if not substituted, or use a marker if substituted? 
                        // Actually, if we substituted, maybe we should indicate it in notes?
                        // But sticking to convention:
                        $componentId = $detail->id ?? 0;
                        $notesText = "Room: {$jobAdviceRoom->room_name}, Rental: {$rentalName}, RentalDetailID: {$componentId}";
                        
                        if ($hasSubstitutedAroma && $aromaProduct && $product->id === $aromaProduct->id) {
                            $originalProductName = $detail->masterProduct->name ?? 'rental detail aroma slot';
                            $notesText .= " (Substituted from {$originalProductName})";
                        }

                        // Pak Hengky 7 Des 2026: aroma/material spesifik per kontrak-gedung-lantai-jenis
                        // ruang-nama ruang. Nama ruangan saja bisa kembar di lantai berbeda ("Lift P2"
                        // UPPER GROUND vs LANTAI 1), jadi master room dicatat agar baris tiap ruangan
                        // tidak tergabung dan aroma SQ bisa dicocokkan ke ruangan yang tepat.
                        $roomRefId = (int) ($jobAdviceRoom->contractRoom?->room_id ?: $jobAdviceRoom->quotationRoom?->room_id ?: 0);
                        if ($roomRefId > 0) {
                            $notesText .= \App\Models\MaterialIssueItem::roomRefNote($roomRefId);
                        }
                        
                        // Qty Issue = Rental Detail Quantity (how many pieces to issue)
                        // BOM Qty = Product BOM Qty (multiplier from master product)
                        // Display "Qty BOM" = Qty Issue × BOM Qty
                        // QA "1 Rental banyak Qty": scale kemasan/pieces by the rental qty so
                        // qty 2 issues twice the material (and twice the units → 2 serial numbers).
                        $qtyIssue = ($detail->quantity ?? 1) * $rentalQtyMultiplier;  // rental_details.quantity × rental qty
                        $bomQty = $product->bom_qty ?? ($product->bom_quantity ?? 1);  // From substituted product if applicable

                        $allMaterials[] = [
                            'product' => $product,
                            'quantity' => $qtyIssue,  // Rental detail quantity × rental qty
                            'room_name' => $jobAdviceRoom->room_name,
                            'notes' => $notesText,
                            'component_id' => $componentId,
                            'bom_quantity' => $bomQty
                        ];
                    }
                }
            }
            
            
            // Do not append quotation aroma/refill if there is no matching rental detail slot.
            // Install Free must follow the selected Master Rental Details exactly.
            } // END FIX Loop linkedJobAdviceRooms
        }

        if (empty($allMaterials)) {
            return;
        }

        // Get warehouse based on building location (city/province → branch → warehouse)
        $warehouse = null;
        $building = $jobSchedule->building;
        $candidateBranchIds = collect();
        
        if ($building) {
            $branch = OperationalAreaService::resolveServiceBranchForBuilding($building);
            
            if ($branch) {
                $candidateBranchIds->push((int) $branch->id);

                $warehouse = OperationalAreaService::resolveWarehouseForBranch($branch);
            } else {
                \Log::warning('No service branch found for building, trying team branch', [
                    'city_id' => $building->city_id,
                    'province_id' => $building->province_id ?: ($building->city?->province_id ?? null),
                    'building_province_id' => $building->province_id,
                    'city_province_id' => $building->city?->province_id,
                ]);
            }
        }
        
        // PRIORITY FALLBACK: Try Team branch if building branch failed
        if (!$warehouse && $jobAssignSchedule->team && $jobAssignSchedule->team->branch_office) {
            $teamBranchId = $jobAssignSchedule->team->branch_office;
            $teamBranch = Branch::where('id', $teamBranchId)
                ->where('is_active', true)
                ->first();
            $warehouse = OperationalAreaService::resolveWarehouseForBranch($teamBranch);
            
            if ($warehouse) {
                $candidateBranchIds->push((int) $teamBranchId);
            }
        }

        $jobSchedule->loadMissing('jobAdvice.contract.quotation', 'jobAdvice.quotation');
        foreach ([
            $jobSchedule->jobAdvice?->contract?->quotation?->branch_id,
            $jobSchedule->jobAdvice?->quotation?->branch_id,
            Auth::user()?->branch_id,
        ] as $branchId) {
            if ($branchId) {
                $candidateBranchIds->push((int) $branchId);
            }
        }

        $candidateBranchIds = $candidateBranchIds->filter()->unique()->values();

        if (!$warehouse && $candidateBranchIds->isNotEmpty()) {
            $branchesById = Branch::whereIn('id', $candidateBranchIds)
                ->where('is_active', true)
                ->get()
                ->keyBy('id');

            foreach ($candidateBranchIds as $candidateBranchId) {
                $warehouse = OperationalAreaService::resolveWarehouseForBranch($branchesById->get($candidateBranchId));

                if ($warehouse) {
                    break;
                }
            }
        }
        
        if (!$warehouse) {
            \Log::error('No branch warehouse available for MaterialIssue creation; refusing first-active warehouse fallback to prevent cross-branch stock/SN mix-up.', [
                'job_schedule_id' => $jobSchedule->id,
                'job_number' => $jobSchedule->job_number,
                'building_id' => $building?->id,
                'building_branch_id' => \Schema::hasColumn('buildings', 'branch_id') ? ($building->branch_id ?? null) : null,
                'building_city_id' => $building->city_id ?? null,
                'building_province_id' => $building->province_id ?? null,
                'team_id' => $jobAssignSchedule->team?->id,
                'team_branch_id' => $jobAssignSchedule->team?->branch_office,
                'candidate_branch_ids' => $candidateBranchIds->all(),
            ]);
            return;
        }

        // MOM CONSOLIDATION: Check if ANY assignment for this SAME JOB NUMBER already has a MaterialIssue
        // If yes, we reuse that MaterialIssue header instead of creating a new one (JKT-MI/...)
        $existingMaterialIssue = null;
        if ($jobSchedule->job_number) {
            $existingMaterialIssue = \App\Models\MaterialIssue::whereHas('jobAssignMaterialIssues.jobAssignSchedule.jobSchedule', function($q) use ($jobSchedule) {
                $q->where('job_number', $jobSchedule->job_number);
            })
            ->whereIn('status', ['pending', 'draft', 'approved']) // Only reuse if not yet 'issued'
            ->where('warehouse_id', $warehouse->id)
            ->first();
        }

        $actorId = Auth::id()
            ?: $jobAssignSchedule->updated_by
            ?: $jobAssignSchedule->created_by
            ?: $jobSchedule->updated_by
            ?: $jobSchedule->created_by
            ?: $jobAssignSchedule->assigned_by
            ?: User::query()->where('is_active', true)->orderBy('id')->value('id')
            ?: User::query()->orderBy('id')->value('id')
            ?: 1;

        if ($existingLinkedMaterialIssue) {
            $materialIssue = $existingLinkedMaterialIssue;
            $issueNumber = $materialIssue->issue_number;
        } elseif ($existingMaterialIssue) {
            $materialIssue = $existingMaterialIssue;
            $issueNumber = $materialIssue->issue_number;
        } else {
            // Create MaterialIssue header (parent record)
            // Use DocumentNumberService to generate number with branch code (e.g., JKT-MI/25-12/0001)
            $documentNumberService = new \App\Services\DocumentNumberService();
            $issueNumber = $documentNumberService->generate(
                'material_issue',
                null, // Let service find branch
                $building ? $building->id : null, 
                null, // Contract
                null, // Quotation
                null, // Survey
                $warehouse ? $warehouse->id : null // Warehouse context
            );
            
            // Note: MaterialIssue is old structure, might not have job_assign_schedule_id
            // We'll create it without linking, items will link via material_issue_id
            $materialIssue = \App\Models\MaterialIssue::create([
                'issue_number' => $issueNumber,
                'warehouse_id' => $warehouse->id, // Dynamic warehouse based on building branch
                'team_id' => $jobAssignSchedule->team_id,
                'issued_by' => $actorId,
                'issue_date' => $jobSchedule->schedule_date ?? $jobAssignSchedule->assigned_date ?? now(),
                'status' => 'pending',
                'notes' => "Auto-created from Job Schedule {$jobSchedule->job_number}",
                'created_by' => $actorId
            ]);
        }

        // MOM Idempotency: Use firstOrCreate to prevent duplicate links
        \App\Models\JobAssignMaterialIssue::firstOrCreate(
            [
                'job_assign_schedule_id' => $jobAssignSchedule->id,
                'material_issue_id' => $materialIssue->id,
            ],
            [
                'created_by' => $actorId
            ]
        );

        // Create MaterialIssueItems linked to MaterialIssue
        $itemsCreated = 0;
        $claimedLegacyItemIds = [];
        foreach ($allMaterials as $material) {
            try {
                // MOM Idempotency: keep separate rental components even when they use the same product in the same room.
                // Example: Rental-1 and Rental-3 can both resolve to the same aroma/refill product.
                $existsInMI = $this->claimExistingMaterialIssueItem($materialIssue->id, $jobAssignSchedule->id, $material, $claimedLegacyItemIds);

                if (!$existsInMI) {
                    \App\Models\MaterialIssueItem::create([
                        'material_issue_id' => $materialIssue->id,
                        'job_assign_schedule_id' => $jobAssignSchedule->id,
                        'product_id' => $material['product']?->id,
                        'quantity' => $material['quantity'],
                        'unit_price' => 0,
                        'total_price' => 0,
                        'room_name' => $material['room_name'],
                        'notes' => $material['notes'], // Format: "Room: X, Rental: Y, ComponentID: Z"
                        'bom_quantity' => $material['bom_quantity'] ?? 1,
                        'is_copied' => false,
                        'created_by' => $actorId
                    ]);
                    $itemsCreated++;
                }
            } catch (\Exception $e) {
                \Log::error('Failed to create MaterialIssueItem', [
                    'material_issue_id' => $materialIssue->id,
                    'product_id' => $material['product']?->id,
                    'error' => $e->getMessage()
                ]);
            }
        }

        $hasMaterialItemsForAssignment = $materialIssue->items()
            ->where('job_assign_schedule_id', $jobAssignSchedule->id)
            ->exists();

        $lockedStatuses = [
            'barang_siap_diambil',
            'barang_diambil',
            'teknisi_tiba_dilokasi',
            'teknisi_sedang_pengerjaan',
            'teknisi_selesai_pengerjaan',
            'meninggalkan_lokasi',
            'done_job',
            'completed',
            'cancelled',
            'suspend',
            'dpf',
        ];

        if ($hasMaterialItemsForAssignment && in_array($jobSchedule->status, ['new_job', 'scheduled', 'assign_team'], true) && !in_array($jobSchedule->status, $lockedStatuses, true)) {
            $jobSchedule->update([
                'status' => 'assign_material',
                'updated_by' => $actorId,
            ]);
        }
    }

    /**
     * Detect whether a rental detail is an aroma/refill slot.
     * This intentionally checks the rental detail metadata first, because the
     * material structure must come from Master Rental Details, not quotation.
     */
    /**
     * A rental slot that holds a physical unit (diffuser/dispenser) is never an aroma slot.
     *
     * Deliberately checks is_unit on the category AND the type, of BOTH the slot and the
     * resolved product, and treats the slot as a unit if ANY of them says so.
     * isUnitProductByCategory() cannot be reused for this: it returns as soon as the
     * category's is_unit is non-null, so a product whose category is_unit = 0 but whose
     * product_type is_unit = 1 — every "Rental w/QR" service product — reads as non-unit
     * there. Do not "simplify" this back to that helper or to a ?? chain.
     */
    protected function rentalSlotHoldsUnit($detail, $product = null): bool
    {
        $flags = [
            $product?->productCategory?->is_unit,
            $product?->productType?->is_unit,
            $detail?->productCategory?->is_unit,
            $detail?->productType?->is_unit,
        ];

        foreach ($flags as $flag) {
            if ($flag !== null && (bool) $flag) {
                return true;
            }
        }

        return false;
    }

    protected function isAromaRentalDetail($detail, $product = null): bool
    {
        // QA 10 Sep 2026: BOM "Diffuser + Refill" rendered as TWO refill rows in Material
        // Assign. The haystack below includes the product's CATEGORY NAME, and the
        // Rental-w/QR service products live in categories literally named "Aroma Delivery
        // Sys Svc" / "Aroma Delivery System Paket Jasa Scenting ... Pure Scenting" — the
        // word "Aroma" there is the product line, not a refill. That name alone matched,
        // so the caller substituted the diffuser away into the quotation's aroma.
        // Guard on is_unit BEFORE the keyword scan; do not try to blacklist the category
        // names, they vary per scenting package and more keep being added.
        if ($this->rentalSlotHoldsUnit($detail, $product)) {
            return false;
        }

        $haystack = $this->buildMaterialClassificationText([
            $detail->productCategory->name ?? null,
            $detail->productType->name ?? null,
            $product->productCategory->name ?? null,
            $product->productType->name ?? null,
            $product->name ?? null,
            $product->sku ?? null,
            $product->brand_line ?? null,
            $product->variant_name ?? null,
        ]);

        if ($this->containsHandSanitizerMaterialKeywords($haystack)) {
            return false;
        }

        foreach (['aroma', 'scent', 'fragrance', 'luxo', 'artisan', 'signature'] as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }

        return preg_match('/\boil\b/', $haystack) === 1;
    }

    protected function buildMaterialClassificationText(array $parts): string
    {
        return preg_replace('/\s+/', ' ', strtolower(trim(implode(' ', array_filter($parts)))));
    }

    protected function containsHandSanitizerMaterialKeywords(string $haystack): bool
    {
        return str_contains($haystack, 'hand sanitizer')
            || str_contains($haystack, 'sanitizer')
            || str_contains($haystack, 'hs-gel')
            || str_contains($haystack, 'hs gel')
            || str_contains($haystack, 'hs-liquid')
            || str_contains($haystack, 'hs liquid')
            || preg_match('/\bhs\s*refill\b/', $haystack) === 1
            || preg_match('/\bhsr[-\s]/', $haystack) === 1
            || preg_match('/\bhsd[-\s]/', $haystack) === 1;
    }

    /**
     * Product unit/non-unit classification must follow product_categories.is_unit.
     * ProductType is only a legacy fallback when the product has no category, and
     * name keywords are a last resort for products that have neither.
     *
     * Order matters. The keyword check used to run FIRST, which meant any product whose
     * category/type/name mentioned "hand sanitizer" / "refill" / "cleaner" was forced to
     * non-unit before is_unit was ever consulted. That misclassified 16 physical dispensers
     * (e.g. "Dispenser Hand Sanitizer 7600S--A", all serial-number tracked) as consumables,
     * so autoCreateMaterialIssue()'s install-job filter silently skipped them and they could
     * never be issued on an IR job — the category name "Hand Sanitizer Disp" alone was
     * enough to trigger it, so renaming products could not have helped.
     *
     * NOTE: product_categories.is_unit is NOT NULL DEFAULT 0, so the `!== null` guard below
     * is always satisfied once the relation is loaded. In practice that makes the keyword
     * branch dead for any product that has a category — it is retained only for
     * category-less and type-less legacy rows. Do not read it as a safety net.
     */
    protected function isUnitProductByCategory($product): bool
    {
        if (!$product) {
            return false;
        }

        if ($product->productCategory && $product->productCategory->is_unit !== null) {
            return (bool) $product->productCategory->is_unit;
        }

        if ($product->product_category_id) {
            $isUnit = \DB::table('product_categories')
                ->where('id', $product->product_category_id)
                ->value('is_unit');

            if ($isUnit !== null) {
                return (bool) $isUnit;
            }
        }

        if ($product->productType && $product->productType->is_unit !== null) {
            return (bool) $product->productType->is_unit;
        }

        // Last resort: no category and no type to go on, so fall back to naming conventions.
        $haystack = $this->buildMaterialClassificationText([
            $product->productCategory->name ?? null,
            $product->productType->name ?? null,
            $product->name ?? null,
            $product->sku ?? null,
            $product->brand_line ?? null,
            $product->variant_name ?? null,
        ]);

        if (
            $this->containsHandSanitizerMaterialKeywords($haystack)
            || str_contains($haystack, 'refill')
            || str_contains($haystack, 'cleaner')
        ) {
            return false;
        }

        // Nothing classified it: default to non-unit, matching the previous behaviour.
        return false;
    }

    /**
     * Create a single Material Issue Item (DEPRECATED - use autoCreateMaterialIssue instead)
     * 
     * @param \App\Models\JobAssignSchedule $jobAssignSchedule
     * @param \App\Models\MasterProduct $product
     * @param int $quantity
     * @param string|null $roomName
     * @return void
     */
    protected function createMaterialIssueItem($jobAssignSchedule, $product, $quantity, $roomName = null)
    {
        \App\Models\MaterialIssueItem::create([
            'job_assign_schedule_id' => $jobAssignSchedule->id,
            'product_id' => $product->id,
            'quantity' => $quantity,
            'unit_price' => 0, // Material issue doesn't track pricing
            'total_price' => 0,
            'room_name' => $roomName,
            'notes' => 'Auto-created from Job Advice materials',
            'is_copied' => false,
            'created_by' => Auth::id()
        ]);
    }


    /**
     * Return units to warehouse for Remove Jobs
     *
     * @param JobSchedule $jobSchedule
     * @return void
     */
    private function returnUnitsToWarehouse(JobSchedule $jobSchedule)
    {
        try {
            \Log::info("🔄 Processing Return Units to Warehouse for Job {$jobSchedule->job_number} (Type: {$jobSchedule->type})");

            $jobAdvice = $jobSchedule->jobAdvice;
            if (!$jobAdvice) {
                \Log::warning("⚠️ No Job Advice found for Job {$jobSchedule->job_number}. Cannot return units.");
                return;
            }

            // Determine Warehouse: the building branch's Gudang Default. Never fall
            // back to an arbitrary warehouse of another branch — units would land
            // in the wrong branch's stock.
            $building = $jobSchedule->building;
            $warehouse = $building?->branch_id
                ? app(\App\Services\Warehouse\BranchWarehouseResolver::class)->findDefaultForBranch($building->branch_id)
                : null;

            if (!$warehouse) {
                \Log::error("❌ No active warehouse found in the job's branch to return units to.", [
                    'job_schedule_id' => $jobSchedule->id,
                    'branch_id' => $building?->branch_id,
                ]);
                return;
            }

            $rooms = $jobAdvice->rooms;
            $totalReturned = 0;
            $customerId = $jobAdvice->customer_id ?? $jobAdvice->quotation?->customer_id ?? $jobAdvice->contract?->customer_id;

            if (!$customerId && $building) {
                 if ($building->customer_id) {
                     $customerId = $building->customer_id;
                 }
            }

            if (!$customerId) {
                \Log::warning("⚠️ Could not determine Customer ID for Unit Return.");
                return;
            }

            foreach ($rooms as $jaRoom) {
                // Determine target Room ID (Master Room)
                $masterRoomId = $jaRoom->contractRoom?->room_id ?? $jaRoom->quotationRoom?->room_id;
                
                if (!$masterRoomId) {
                    \Log::warning("⚠️ JA Room {$jaRoom->id} has no linked Room ID. Skipping.");
                    continue;
                }

                // Check for specific units (UnitOnWall) installed in this room for this customer
                $unitsOnWall = UnitOnWall::where('customer_id', $customerId)
                    ->where('room_id', $masterRoomId)
                    ->where('status', 'active')
                    ->get();

                foreach ($unitsOnWall as $unit) {
                    // 1. Update Warehouse Product Stock
                    $unitMasterProduct = MasterProduct::find($unit->product_id);
                    $warehouseProduct = WarehouseProduct::firstOrCreate(
                        ['warehouse_id' => $warehouse->id, 'master_product_id' => $unit->product_id],
                        [
                            'quantity' => 0,
                            'minimum_stock' => $unitMasterProduct->minimum_stock ?? 0,
                            'maximum_stock' => $unitMasterProduct->maximum_stock ?? 0,
                            'created_by' => auth()->id(),
                        ]
                    );

                    $warehouseProduct->increment('quantity', 1);

                    // 2. Create Inventory Movement
                    InventoryMovement::create([
                        'movement_no' => 'MV-' . now()->format('ymdHis') . '-' . mt_rand(1000, 9999),
                        'movement_type' => 'return',
                        'warehouse_id' => $warehouse->id,
                        'master_product_id' => $unit->product_id,
                        'quantity' => 1,
                        'unit_price' => 0,
                        'total_value' => 0,
                        'movement_date' => now(),
                        'reference_no' => $jobSchedule->job_number,
                        'reference_type' => 'job_schedule',
                        'notes' => "Returned from Customer: {$unit->customer_name}, Room: {$unit->room_name} (Serial: {$unit->serial_number}). Ex-installed.",
                        'created_by' => auth()->id(),
                        'updated_by' => auth()->id()
                    ]);

                    // 3. Update UnitOnWall Status
                    $unit->update([
                        'status' => 'removed',
                        'notes' => ($unit->notes ? $unit->notes . "\n" : "") . "Removed via Job {$jobSchedule->job_number} returned to {$warehouse->name} on " . now()->format('Y-m-d'),
                        'updated_by' => auth()->id()
                    ]);

                    // 4. Create History
                    UnitOnWallHistory::create([
                        'unit_on_wall_id' => $unit->id,
                        'action' => 'remove',
                        'action_date' => now(),
                        'job_schedule_id' => $jobSchedule->id,
                        'technician_id' => $jobSchedule->assigned_technician_id,
                        'notes' => "Unit removed and returned to warehouse {$warehouse->name}. Stock incremented.",
                        'created_by' => auth()->id()
                    ]);

                    $totalReturned++;
                }
            }

            \Log::info("✅ Successfully returned {$totalReturned} units to warehouse {$warehouse->name} for Job {$jobSchedule->job_number}");

        } catch (\Exception $e) {
            \Log::error("❌ Failed to return units to warehouse: " . $e->getMessage());
        }
    }

    /**
     * Check assignment status for multiple jobs (Bulk Action)
     * Used for Assign Team modal to show room details and existing assignments
     */
    public function checkBulkAssignments(Request $request)
    {
        try {
            $jobIds = $request->input('job_ids', []);
            $strictSelection = $request->boolean('strict_selection', false);
            $expandGroupedRows = $request->boolean('expand_grouped_rows', false);
            $selectedRoomIds = collect($request->input('selected_room_ids', []))
                ->filter(fn ($roomId) => is_numeric($roomId))
                ->map(fn ($roomId) => (int) $roomId)
                ->filter(fn ($roomId) => $roomId > 0)
                ->unique()
                ->values();
            
            if (empty($jobIds)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'No jobs selected'
                ], 422);
            }
            
            // Get selected jobs
            $selectedJobs = JobSchedule::whereIn('id', $jobIds)->get();
            
            $allRooms = [];
            $processedJobIds = [];
            $canAssignCount = 0;
            $alreadyAssignedCount = 0;

            if ($strictSelection && $selectedRoomIds->isNotEmpty()) {
                $selectedRooms = \App\Models\JobScheduleRoom::with([
                        'jobSchedule.jobAssignSchedules.team',
                        'jobSchedule.jobAssignSchedules.jobAssignMaterialIssues.materialIssue.items',
                        'roomAssignment.team',
                        'jobAdviceRoom.rentalProduct',
                        'rentals.jobAdviceRoom.rentalProduct',
                    ])
                    ->whereIn('id', $selectedRoomIds->all())
                    ->get();

                foreach ($selectedRooms as $room) {
                    $job = $room->jobSchedule;
                    if (!$job) {
                        continue;
                    }

                    $activeAssignment = \App\Models\JobAssignSchedule::where('job_schedule_id', $job->id)
                        ->where('status', '!=', 'cancelled')
                        ->with('team')
                        ->orderBy('id', 'desc')
                        ->first();

                    $roomAssignment = \App\Models\JobScheduleRoomAssignment::where('job_schedule_id', $job->id)
                        ->where('job_schedule_room_id', $room->id)
                        ->where('status', '!=', 'cancelled')
                        ->whereNull('deleted_at')
                        ->with('team')
                        ->latest()
                        ->first();

                    $thisRoomHasMaterial = false;
                    foreach ($job->jobAssignSchedules as $jas) {
                        foreach ($jas->jobAssignMaterialIssues as $jami) {
                            if ($jami->materialIssue && $jami->materialIssue->items->where('room_name', $room->room_name)->count() > 0) {
                                $thisRoomHasMaterial = true;
                                break 2;
                            }
                        }
                    }

                    $currentStatus = $job->status;
                    if (in_array($currentStatus, ['barang_dipersiapkan', 'barang_siap_diambil', 'barang_diambil', 'material_issue'], true) && !$thisRoomHasMaterial) {
                        $currentStatus = 'scheduled';
                    }

                    $isAssigned = (bool) ($roomAssignment?->team || $activeAssignment?->team);
                    $rentalName = $room->rentals
                        ->map(fn ($rentalLink) => $rentalLink->jobAdviceRoom?->rentalProduct?->rental_name)
                        ->filter()
                        ->unique()
                        ->values()
                        ->implode(', ');

                    if ($rentalName === '') {
                        $rentalName = $room->jobAdviceRoom?->rentalProduct?->rental_name ?? '-';
                    }

                    $allRooms[] = [
                        'id' => $room->id,
                        'job_id' => $job->id,
                        'room_name' => $room->room_name,
                        'job_number' => $job->job_number ?? 'No Job No',
                        'status' => $isAssigned ? (($job->material_checked) ? 'already_assigned' : 'can_reassign') : 'will_assign',
                        'team_id' => $roomAssignment?->team_id ?? ($activeAssignment?->team_id ?? null),
                        'team_name' => $roomAssignment?->team?->team_name ?? $activeAssignment?->team?->team_name ?? '-',
                        // BUG #31: a single physical room can host 2+ different
                        // rentals (e.g. "unit+refill" and "unit only" sharing the
                        // same room_name), each its own JobScheduleRoom/JobAdviceRoom
                        // row. The Material Assign confirmation list groups multiple
                        // room ids under one checkbox in the underlying table, so
                        // checking ONE row there can expand to 2+ rows here — with
                        // nothing to tell them apart, QA read this as a duplicate-row
                        // bug. Surface the rental name so each row is identifiable.
                        'rental_name' => $rentalName,
                        'job_status' => $currentStatus,
                        'material_checked' => (bool) $job->material_checked,
                        // Explicit signal for the Material Assign confirmation dialog: whether
                        // THIS room already has a generated MaterialIssueItem. job_status alone
                        // is not reliable here — e.g. a job can be status "assign_material"
                        // while one of its rooms still has zero material (a prior generation
                        // bug skipped it), and job_status intentionally does not revert to
                        // "scheduled" for that case (see
                        // test_selected_assign_material_room_stays_assign_material_without_material_items).
                        'has_material' => $thisRoomHasMaterial,
                        'display_text' => $room->room_name,
                    ];
                }

                return response()->json([
                    'status' => 'success',
                    'data' => $this->annotateRoomLocks($allRooms),
                ]);
            }
            
            foreach ($selectedJobs as $selectedJob) {
                
                if ($strictSelection) {
                    // Material Assign stays selection-based, but Job View rows can visually
                    // represent multiple sibling schedules. Expand only to the exact visual
                    // grouping key (JA + building + type + period), not every service in the JA.
                    $strictQuery = JobSchedule::with([
                            'jobAssignSchedules.team',
                            'jobAssignSchedules.jobAssignMaterialIssues.materialIssue.items',
                            'jobScheduleRooms',
                        ])
                        ->whereNull('deleted_at');

                    if ($expandGroupedRows && $selectedJob->job_advice_id) {
                        $strictQuery
                            ->where('job_advice_id', $selectedJob->job_advice_id)
                            ->where('building_id', $selectedJob->building_id)
                            ->where('type', $selectedJob->type)
                            // QA batch 4: kunjungan yang sama (JobSchedule::serviceVisitKey()).
                            ->where(fn ($query) => $selectedJob->constrainToSameServiceVisit($query))
                            ->where(function ($query) use ($selectedJob) {
                                if ($selectedJob->job_number) {
                                    $query->where('job_number', $selectedJob->job_number);
                                } else {
                                    $query->whereNull('job_number');
                                }
                            });
                    } else {
                        $strictQuery->where('id', $selectedJob->id);
                    }

                    $siblings = $strictQuery->get()
                        ->filter(fn ($sibling) => (int) $sibling->id === (int) $selectedJob->id
                            || $sibling->isSameServiceVisitAs($selectedJob))
                        ->values();
                } else {
                    // Find all siblings to ensure we get the whole group for team assignment flows.
                    $query = JobSchedule::with(['jobAssignSchedules.team', 'jobAssignSchedules.jobAssignMaterialIssues.materialIssue.items', 'jobScheduleRooms'])
                         ->whereNull('deleted_at');

                    // Try Primary Scope: Job Number
                    if ($selectedJob->job_number) {
                        $query->where('job_number', $selectedJob->job_number);
                    } else {
                         $query->where('job_advice_id', $selectedJob->job_advice_id)
                               ->where('building_id', $selectedJob->building_id)
                               ->where('type', $selectedJob->type);
                    }
                    
                    $siblings = $query->get();
                    
                    // FALLBACK: expand visual siblings for assignment flows, but not material assign.
                    if ($selectedJob->job_advice_id) {
                         $queryFallback = JobSchedule::with(['jobAssignSchedules.team', 'jobAssignSchedules.jobAssignMaterialIssues.materialIssue.items', 'jobScheduleRooms'])
                            ->where('job_advice_id', $selectedJob->job_advice_id)
                            ->where('type', $selectedJob->type)
                            ->whereNull('deleted_at');
                            
                         if ($selectedJob->building_id) {
                             $queryFallback->where('building_id', $selectedJob->building_id);
                         }

                         $fallbackSiblings = $queryFallback->get();
                            
                         if ($fallbackSiblings->count() > $siblings->count()) {
                             $siblings = $fallbackSiblings;
                         }
                    }
                }
                
                $hasAnyRoomAssignment = \App\Models\JobScheduleRoomAssignment::whereIn('job_schedule_id', $siblings->pluck('id'))
                    ->where('status', '!=', 'cancelled')
                    ->whereNull('deleted_at')
                    ->exists();

                foreach ($siblings as $job) {
                    if (in_array($job->id, $processedJobIds)) {
                        continue;
                    }
                    $processedJobIds[] = $job->id;

                    // Hengky 21 Des (MDO-CSR/26-12/0002): ruangan job asal "Pekerjaan tidak selesai"
                    // sudah ada di job lanjutan; jangan tampil dobel di popup MA/Assign Team.
                    if ($job->allRoomsMovedToFollowUp()) {
                        continue;
                    }
                    
                    // Determine Job-Level Active Team (Primary)
                    // IMPORTANT: Direct database query to get latest data after unassign
                    // This ensures we get fresh data, not cached relationship data
                    $activeAssignment = \App\Models\JobAssignSchedule::where('job_schedule_id', $job->id)
                        ->where('status', '!=', 'cancelled')
                        ->with('team')
                        ->orderBy('id', 'desc')
                        ->first();
                    
                    $primaryTeam = null;
                    if ($activeAssignment && $activeAssignment->team) {
                        $primaryTeam = $activeAssignment->team->team_name;
                    }

                    // 1. Check for valid JobScheduleRooms (New Structure)
                    if ($job->jobScheduleRooms && $job->jobScheduleRooms->isNotEmpty()) {
                        foreach ($job->jobScheduleRooms as $room) {
                            // Check for specific room assignment
                            $roomAssignment = \App\Models\JobScheduleRoomAssignment::where('job_schedule_id', $job->id)
                                ->where('job_schedule_room_id', $room->id)
                                ->where('status', '!=', 'cancelled') // MOM FIX: Ignore cancelled assignments
                                ->whereNull('deleted_at')
                                ->with('team')
                                ->latest()
                                ->first();
                                
                            $isAssigned = false;
                            $teamName = '-';
                            
                            if ($roomAssignment && $roomAssignment->team) {
                                $isAssigned = true;
                                $teamName = $roomAssignment->team->team_name;
                            } elseif (!$hasAnyRoomAssignment && $primaryTeam) {
                                // Inherit job assignment ONLY if job doesn't use granular room assignments
                                $isAssigned = true;
                                $teamName = $primaryTeam;
                            }
                            
                            // MOM Fix: Granular Status v2 for Popup
                            $currentStatus = $job->status;
                            if (in_array($currentStatus, ['assign_material', 'barang_dipersiapkan', 'barang_siap_diambil', 'barang_diambil', 'material_issue'])) {
                                // 1. Check if THIS specific room has material
                                $thisRoomHasMaterial = false;
                                foreach ($job->jobAssignSchedules as $jas) {
                                    foreach ($jas->jobAssignMaterialIssues as $jami) {
                                        if ($jami->materialIssue && $jami->materialIssue->items->where('room_name', $room->room_name)->count() > 0) {
                                            $thisRoomHasMaterial = true;
                                            break 2;
                                        }
                                    }
                                }

                                if (!$thisRoomHasMaterial) {
                                    // 2. Check if ANY room in ANY sibling job has material
                                    $anyRoomHasMaterialInGroup = false;
                                    foreach ($siblings as $anySiblingJob) {
                                        foreach ($anySiblingJob->jobScheduleRooms as $siblingRoom) {
                                            foreach ($anySiblingJob->jobAssignSchedules as $jas) {
                                                foreach ($jas->jobAssignMaterialIssues as $jami) {
                                                    if ($jami->materialIssue && $jami->materialIssue->items->where('room_name', $siblingRoom->room_name)->count() > 0) {
                                                        $anyRoomHasMaterialInGroup = true;
                                                        break 4;
                                                    }
                                                }
                                            }
                                        }
                                    }

                                    if ($anyRoomHasMaterialInGroup) {
                                        $currentStatus = 'scheduled';
                                    }
                                }
                            }

                        // Determine status: can we reassign?
                        // MOM: allow reassign if has team but material not yet checked by tech
                        $status = 'will_assign';
                        if ($isAssigned) {
                            $status = ($job->material_checked) ? 'already_assigned' : 'can_reassign';
                        }

                        $allRooms[] = [
                            'id' => $room->id,
                            'job_id' => $job->id,
                            'room_name' => $room->room_name,
                            'job_number' => $job->job_number ?? 'No Job No',
                            'status' => $status,
                            'team_id' => $roomAssignment?->team_id ?? ($activeAssignment?->team_id ?? null),
                            'team_name' => $teamName,
                            'job_status' => $currentStatus, // Use dynamic granular status
                            'material_checked' => (bool)$job->material_checked,
                            'display_text' => $room->room_name . ($isAssigned ? " (assigned to {$teamName})" : "")
                        ];
                    }
                } else {
                    // 2. Legacy/Fragmented Structure: Job itself represents the room
                    $isAssigned = !empty($primaryTeam);
                    $teamName = $primaryTeam ?? '-';
                    
                    $status = 'will_assign';
                    if ($isAssigned) {
                        $status = ($job->material_checked) ? 'already_assigned' : 'can_reassign';
                    }
                    
                    $allRooms[] = [
                        'id' => 'job_' . $job->id, // Special flag
                        'job_id' => $job->id,
                        'room_name' => $job->room_name ?? 'Main Job Room',
                        'job_number' => $job->job_number ?? 'No Job No',
                        'status' => $status,
                        'team_id' => $activeAssignment?->team_id ?? null,
                        'team_name' => $teamName,
                        'job_status' => $job->status, // Added for frontend filtering
                        'material_checked' => (bool)$job->material_checked,
                        'display_text' => ($job->room_name ?? 'Main Job Room') . ($isAssigned ? " (assigned to {$teamName})" : "")
                    ];
                }
            }
        }
            
            return response()->json([
                'status' => 'success',
                'data' => $this->annotateRoomLocks($allRooms)
            ]);
            
        } catch (\Exception $e) {
            \Log::error('Error checking bulk assignments: ' . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to check assignments: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Tim 4 Des 2026 (uji Pak Hengky): ruangan yang di-SUSPEND (atau di-HOLD Ganti Rental) pada
     * tanggal job-nya tetap muncul di popup Material Assign dan bisa dicentang, walau server
     * diam-diam melewatinya. Setiap baris kini membawa penanda kunci supaya popup menampilkannya
     * abu-abu dan tidak bisa dipilih.
     *
     * @param  array<int, array<string, mixed>>  $rooms
     * @return array<int, array<string, mixed>>
     */
    /**
     * @param  array<int|string>  $roomIds  JobScheduleRoom ids
     * @return list<int> ids yang di-SUSPEND / HOLD pada tanggal job-nya
     */
    private function lockedMaterialAssignRoomIds(array $roomIds): array
    {
        $ids = collect($roomIds)->filter(fn ($id) => is_numeric($id))->map(fn ($id) => (int) $id)->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        return \App\Models\JobScheduleRoom::with(['jobSchedule', 'jobAdviceRoom'])
            ->whereIn('id', $ids->all())
            ->get()
            ->filter(fn ($room) => $room->jobSchedule && $this->isMaterialAssignRoomLocked($room, $room->jobSchedule))
            ->map(fn ($room) => (int) $room->id)
            ->values()
            ->all();
    }

    private function isMaterialAssignRoomLocked($jobScheduleRoom, ?JobSchedule $jobSchedule): bool
    {
        return app(\App\Services\Operational\ContractRoomSuspensionService::class)->isJobScheduleRoomSuspended($jobScheduleRoom, $jobSchedule)
            || app(\App\Services\Operational\ChangeRentalHoldService::class)->isJobScheduleRoomHeld($jobScheduleRoom, $jobSchedule);
    }

    private function annotateRoomLocks(array $rooms): array
    {
        if ($rooms === []) {
            return $rooms;
        }

        $suspensions = app(\App\Services\Operational\ContractRoomSuspensionService::class);
        $holds = app(\App\Services\Operational\ChangeRentalHoldService::class);

        $roomIds = collect($rooms)->pluck('id')->filter(fn ($id) => is_numeric($id))->map(fn ($id) => (int) $id)->unique()->values();
        $scheduleRooms = $roomIds->isEmpty()
            ? collect()
            : \App\Models\JobScheduleRoom::with(['jobSchedule', 'jobAdviceRoom'])->whereIn('id', $roomIds->all())->get()->keyBy('id');

        $jobIds = collect($rooms)->pluck('id')->filter(fn ($id) => is_string($id) && str_starts_with($id, 'job_'))
            ->map(fn ($id) => (int) substr($id, 4))->unique()->values();
        $jobs = $jobIds->isEmpty() ? collect() : JobSchedule::whereIn('id', $jobIds->all())->get()->keyBy('id');

        foreach ($rooms as &$row) {
            $suspended = false;
            $held = false;

            if (is_numeric($row['id'] ?? null)) {
                $scheduleRoom = $scheduleRooms->get((int) $row['id']);
                if ($scheduleRoom && $scheduleRoom->jobSchedule) {
                    $suspended = $suspensions->isJobScheduleRoomSuspended($scheduleRoom, $scheduleRoom->jobSchedule);
                    $held = ! $suspended && $holds->isJobScheduleRoomHeld($scheduleRoom, $scheduleRoom->jobSchedule);
                }
            } elseif (is_string($row['id'] ?? null) && str_starts_with($row['id'], 'job_')) {
                $job = $jobs->get((int) substr($row['id'], 4));
                $suspended = $job && $suspensions->jobBlockReason($job) !== null;
            }

            $row['is_suspended'] = $suspended;
            $row['is_held'] = $held;
        }
        unset($row);

        return $rooms;
    }

    // ========================================
    // BA FILES (Berita Acara) Methods
    // ========================================

    /**
     * Upload BA file for a job (job number), not per room.
     *
     * Catatan klien #11 (Des 2026): baris BA Files harus per JOB (satu nomor job = satu
     * kunjungan, semua ruangannya). Ruangan tidak lagi wajib; file disimpan di
     * job_schedule yang sedang dibuka dan berlaku untuk seluruh job_schedule dengan
     * nomor job yang sama (lihat JobScheduleBaFile::jobScheduleIdsSharingBa()).
     * room_id masih diterima (opsional) agar klien lama tidak patah.
     */
    public function uploadBaFile(Request $request, JobSchedule $jobSchedule)
    {
        $request->validate([
            'room_id' => 'nullable|exists:master_rooms,id',
            'file' => 'required|file|mimes:pdf,jpg,jpeg,png,doc,docx|max:10240', // Max 10MB
        ], [
            'file.required' => 'Silakan pilih file BA untuk diupload.',
            'file.mimes' => 'Format file BA harus pdf, jpg, jpeg, png, doc, atau docx.',
            'file.max' => 'Ukuran file BA maksimal 10 MB.',
        ]);

        try {
            $file = $request->file('file');
            $roomId = $request->filled('room_id') ? (int) $request->room_id : null;

            $roomName = null;
            if ($roomId) {
                $roomName = \App\Models\MasterRoom::whereKey($roomId)->value('room_name');
            }

            // Create upload directory if not exists
            $uploadDir = 'uploads/ba-files/' . $jobSchedule->id;
            $publicPath = public_path($uploadDir);
            if (!file_exists($publicPath)) {
                mkdir($publicPath, 0755, true);
            }

            // Generate unique filename
            $originalName = $file->getClientOriginalName();
            $fileSize = $file->getSize();
            $mimeType = $file->getClientMimeType();
            $fileName = time() . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '_', $originalName);
            $filePath = $uploadDir . '/' . $fileName;
            
            // Move file
            $file->move($publicPath, $fileName);

            // Create BA file record
            $baFile = \App\Models\JobScheduleBaFile::create([
                'job_schedule_id' => $jobSchedule->id,
                'room_id' => $roomId,
                'room_name' => $roomName,
                'file_name' => $originalName,
                'file_path' => $filePath,
                'file_size' => $fileSize,
                'mime_type' => $mimeType,
                'file_type' => 'report',
                'verification_status' => 'pending',
                'uploaded_by' => Auth::id(),
                'uploaded_at' => now(),
                'created_by' => Auth::id(),
                'updated_by' => Auth::id(),
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'BA File berhasil diupload.',
                'data' => $baFile->load('uploader')
            ]);

        } catch (\Exception $e) {
            \Log::error('Error uploading BA file: ' . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => 'Gagal mengupload file: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get BA files for a job schedule
     */
    public function getBaFiles(JobSchedule $jobSchedule)
    {
        // BA per job (nomor job): ikutkan file yang tersimpan di job_schedule saudara.
        $baFiles = \App\Models\JobScheduleBaFile::forJob($jobSchedule)
            ->with(['uploader', 'verifier', 'room'])
            ->orderBy('room_id')
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $baFiles
        ]);
    }

    /**
     * Update BA file checkboxes (Needed for Invoice, Approved)
     * Point 10: Auto-save checkboxes
     */
    public function updateBaFileCheckbox(Request $request, $baFileId)
    {
        try {
            $baFile = \App\Models\JobScheduleBaFile::findOrFail($baFileId);
            
            $user = auth()->user();

            // Permission Check
            $canEdit = $user->hasPermission('operational.job-schedules.update') || $user->hasPermission('operational.job-schedules.edit') || $user->hasPermission('operational.job-schedules.update.view');
            $canApprove = $user->hasPermission('operational.job-schedules.approve-ba') || $user->hasPermission('operational.job-schedules.approve-ba.view') || $user->hasPermission('operational.job-schedules.approve');

            // 1. If changing 'needed_for_invoice', require Edit
            if ($request->has('needed_for_invoice') && !$canEdit) {
                 return response()->json([
                    'status' => 'error',
                    'message' => 'Maaf, Anda tidak memiliki akses Edit Job Schedules.'
                ], 403);
            }

            // 2. If changing 'is_approved' (via checkbox?), require Approve
            if ($request->has('is_approved') && !$canApprove) {
                 return response()->json([
                    'status' => 'error',
                    'message' => 'Maaf, Anda tidak memiliki akses Approve BA Files.'
                ], 403);
            }

            if ($request->has('needed_for_invoice')) {
                $baFile->needed_for_invoice = (bool)$request->needed_for_invoice;
            }

            if ($request->has('is_approved')) {
                $baFile->is_approved = (bool)$request->is_approved;
            }

            $baFile->updated_by = Auth::id();
            $baFile->save();

            return response()->json([
                'status' => 'success',
                'message' => 'Data BA berhasil diperbarui.'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Gagal memperbarui data BA: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Preview BA file
     */
    public function previewBaFile($baFileId)
    {
        $baFile = \App\Models\JobScheduleBaFile::findOrFail($baFileId);
        $filePath = public_path($baFile->file_path);

        if (!file_exists($filePath)) {
            abort(404, 'File not found');
        }

        return response()->file($filePath);
    }

    /**
     * Approve BA file
     */
    public function approveBaFile(Request $request, $baFileId)
    {
        $user = auth()->user();
        if (!$user->hasPermission('operational.job-schedules.approve-ba') && 
            !$user->hasPermission('operational.job-schedules.approve-ba.view') && 
            !$user->hasPermission('operational.job-schedules.approve')) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized. Missing permission to approve BA files.'
            ], 403);
        }

        $baFile = \App\Models\JobScheduleBaFile::findOrFail($baFileId);

        if ($baFile->verification_status !== 'pending') {
            return response()->json([
                'status' => 'error',
                'message' => 'File ini sudah diproses sebelumnya.'
            ], 400);
        }

        try {
            $baFile->verify(Auth::id(), $request->notes);

            // Link to existing invoice if any. verify() sudah tersimpan, jadi kegagalan menautkan
            // ke invoice tidak boleh membuat approve terlihat gagal (dulu: 500 "Unknown column
            // 'file_size'" padahal BA sudah verified setelah refresh).
            $linkWarning = null;
            try {
                $this->linkBaFileToExistingInvoice($baFile);
            } catch (\Throwable $linkError) {
                \Log::warning('BA file #' . $baFile->id . ' verified, but linking to invoice failed: ' . $linkError->getMessage());
                $linkWarning = 'File BA belum tertaut ke invoice (detail di log server).';
            }

            return response()->json([
                'status' => 'success',
                'message' => $linkWarning
                    ? 'BA File berhasil di-approve, tetapi gagal ditautkan ke invoice. Silakan lampirkan manual di invoice bila perlu.'
                    : 'BA File berhasil di-approve.',
                'warning' => $linkWarning,
                'data' => $baFile->fresh(['uploader', 'verifier'])
            ]);

        } catch (\Exception $e) {
            \Log::error('Error approving BA file: ' . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => 'Gagal approve file: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Reject BA file
     */
    public function rejectBaFile(Request $request, $baFileId)
    {
        $request->validate([
            'notes' => 'required|string',
        ]);

        if (!auth()->user()->hasPermission('operational.job-schedules.approve-ba')) {
             return response()->json([
                 'status' => 'error',
                 'message' => 'Unauthorized. Missing permission: operational.job-schedules.approve-ba'
             ], 403);
        }

        $baFile = \App\Models\JobScheduleBaFile::findOrFail($baFileId);

        if ($baFile->verification_status !== 'pending') {
            return response()->json([
                'status' => 'error',
                'message' => 'File ini sudah diproses sebelumnya.'
            ], 400);
        }

        try {
            $baFile->reject(Auth::id(), $request->notes);

            return response()->json([
                'status' => 'success',
                'message' => 'BA File ditolak.',
                'data' => $baFile->fresh(['uploader', 'verifier'])
            ]);

        } catch (\Exception $e) {
            \Log::error('Error rejecting BA file: ' . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => 'Gagal reject file: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Delete BA file
     */
    public function deleteBaFile($baFileId)
    {
        $baFile = \App\Models\JobScheduleBaFile::findOrFail($baFileId);

        try {
            // Remove from InvoiceFile linked records to prevent broken links
            $cleanPath = str_replace('uploads/', '', $baFile->file_path);
            \App\Models\InvoiceFile::where('file_path', $cleanPath)->delete();

            // Delete physical file
            $filePath = public_path($baFile->file_path);
            if (file_exists($filePath)) {
                unlink($filePath);
            }

            // Soft delete record
            $baFile->delete();

            return response()->json([
                'status' => 'success',
                'message' => 'BA File berhasil dihapus.'
            ]);

        } catch (\Exception $e) {
            \Log::error('Error deleting BA file: ' . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => 'Gagal menghapus file: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Link a BA file to an existing invoice for the same contract and period
     */
    private function linkBaFileToExistingInvoice($baFile)
    {
        $jobSchedule = $baFile->jobSchedule;
        if (!$jobSchedule || !$jobSchedule->schedule_date) return;

        $contractNumber = $jobSchedule->contract_number;
        // Fallback for contract number
        if (!$contractNumber) {
            if ($jobSchedule->jobAdvice && $jobSchedule->jobAdvice->contract) {
                $contractNumber = $jobSchedule->jobAdvice->contract->contract_number;
            } elseif ($jobSchedule->periodicJob && $jobSchedule->periodicJob->contract) {
                $contractNumber = $jobSchedule->periodicJob->contract->contract_number;
            }
        }

        if ($contractNumber) {
            $contract = \App\Models\Contract::where('contract_number', $contractNumber)->first();
            if ($contract && $contract->start_date) {
                $startDate = \Carbon\Carbon::parse($contract->start_date);
                $scheduleDate = \Carbon\Carbon::parse($jobSchedule->schedule_date);
                
                // Use monthly interval logic consistent with hasActiveInvoice
                $diffInMonths = $startDate->diffInMonths($scheduleDate);
                // Kontrak DP: lampiran BA milik invoice CI bulan itu, bukan invoice DP.
                $periodName = $contract->usesDownPayment()
                    ? 'Bulan ' . ((int) $diffInMonths + 1)
                    : "Period " . ($diffInMonths + 1);

                $invoice = \App\Models\Invoice::where('contract_number', $contractNumber)
                    ->where('period_invoice', $periodName)
                    ->where('invoice_status', '!=', 'cancelled')
                    ->first();

                if ($invoice) {
                    $cleanPath = str_replace('uploads/', '', $baFile->file_path);
                    
                    // Check if already linked
                    $exists = \App\Models\InvoiceFile::where('invoice_id', $invoice->id)
                        ->where('file_path', $cleanPath)
                        ->exists();

                    if (!$exists) {
                        // Kolom inti sama dengan InvoiceGenerationService::attachApprovedBaFiles.
                        // Tabel invoice_files di prod TIDAK punya file_size/mime_type/uploaded_by/
                        // uploaded_at, jadi kolom opsional hanya diisi bila memang ada.
                        $attributes = [
                            'invoice_id' => $invoice->id,
                            'file_type' => 'attachment',
                            'file_name' => $baFile->invoiceAttachmentName(),
                            'file_path' => $cleanPath,
                            'description' => $baFile->invoiceAttachmentDescription($jobSchedule->job_number),
                        ];
                        $optionalAttributes = [
                            'created_by' => Auth::id(),
                            'file_size' => $baFile->file_size,
                            'mime_type' => $baFile->mime_type,
                            'uploaded_by' => $baFile->uploaded_by,
                            'uploaded_at' => $baFile->uploaded_at,
                        ];
                        $invoiceFileColumns = \Illuminate\Support\Facades\Schema::getColumnListing('invoice_files');
                        foreach ($optionalAttributes as $column => $optionalValue) {
                            if (in_array($column, $invoiceFileColumns, true)) {
                                $attributes[$column] = $optionalValue;
                            }
                        }

                        // forceFill: created_by tidak ada di $fillable InvoiceFile.
                        (new \App\Models\InvoiceFile())->forceFill($attributes)->save();
                        \Log::info("BA File #{$baFile->id} linked to existing Invoice #{$invoice->id}");
                    }
                }
            }
        }
    }
    /**
     * Validate web/admin completion flow so Done Job cannot skip technician steps.
     *
     * @param JobSchedule $jobSchedule
     * @param string|null $targetStatus
     * @return bool|array
     */
    private function validateWebCompletionTransition(JobSchedule $jobSchedule, ?string $targetStatus)
    {
        if (!$targetStatus || $targetStatus === $jobSchedule->status) {
            return true;
        }

        if (in_array($targetStatus, ['suspend', 'dpf'], true) && !$jobSchedule->canBeSuspendedOrDpf()) {
            return [
                'status' => 'error',
                'message' => "Suspend/DPF tidak dapat diberlakukan pada job type '{$jobSchedule->display_type}'. Hanya service routine yang bisa di-suspend/dpf.",
                'job_number' => $jobSchedule->job_number ?? 'No Job Number',
                'job_id' => $jobSchedule->id,
                'current_status' => $jobSchedule->status,
                'target_status' => $targetStatus,
            ];
        }

        $completionTargets = ['completed', 'done_job'];
        if (!in_array($targetStatus, $completionTargets, true)) {
            return true;
        }

        // MOM 19 Nov 2026 p6: Done Job dari web menutup semua room sekaligus, jadi ditolak bila
        // ada room kontrak yang sedang di-SUSPEND.
        if (!in_array($jobSchedule->status, $completionTargets, true)
            && ($suspendReason = app(\App\Services\Operational\ContractRoomSuspensionService::class)->jobBlockReason($jobSchedule, false))) {
            return [
                'status' => 'error',
                'message' => $suspendReason,
                'job_number' => $jobSchedule->job_number ?? 'No Job Number',
                'job_id' => $jobSchedule->id,
                'current_status' => $jobSchedule->status,
                'target_status' => $targetStatus,
            ];
        }

        $allowedCurrentStatuses = [
            'in_progress',
            'teknisi_sedang_pengerjaan',
            'teknisi_selesai_pengerjaan',
        ];

        if (in_array($jobSchedule->status, $completionTargets, true)) {
            return true;
        }

        if (!in_array($jobSchedule->status, $allowedCurrentStatuses, true)) {
            return [
                'status' => 'error',
                'message' => 'Done Job hanya bisa dilakukan setelah status job masuk tahap teknisi sedang pengerjaan. Ikuti alur: New Job > Material Assign > Material Prep > Material Ready > On Hand Teknisi > On Progress Teknisi > Done Job.',
                'job_number' => $jobSchedule->job_number ?? 'No Job Number',
                'job_id' => $jobSchedule->id,
                'current_status' => $jobSchedule->status,
                'target_status' => $targetStatus,
            ];
        }

        return true;
    }

    private function completeScheduleRoomsFromWeb(JobSchedule $jobSchedule): void
    {
        $now = now();
        $userId = Auth::id() ?: $jobSchedule->updated_by ?: $jobSchedule->created_by;

        // Item 21: baris ruangan dengan 2+ rental di pivot dipecah dulu menjadi baris per rental
        // (sama seperti APK), supaya Done Job menyelesaikan setiap rental di barisnya sendiri.
        $mobileJobs = app(\App\Http\Controllers\Api\Mobile\JobController::class);
        $rentalRowsByParent = $jobSchedule->jobScheduleRooms()
            ->where('status', '!=', \App\Models\JobScheduleRoom::STATUS_CANCELLED)
            ->with('rentals.jobAdviceRoom')
            ->get()
            ->filter(fn ($scheduleRoom) => $scheduleRoom->rentals->count() >= 2)
            ->map(fn ($scheduleRoom) => [
                'parent' => $scheduleRoom,
                'rows' => $mobileJobs->webRentalScheduleRoomsFor($jobSchedule, $scheduleRoom),
            ]);

        $jobSchedule->jobScheduleRooms()
            ->where('status', '!=', \App\Models\JobScheduleRoom::STATUS_COMPLETED)
            ->update(array_merge([
                'status' => \App\Models\JobScheduleRoom::STATUS_COMPLETED,
                'completed_at' => $now,
                'completed_by' => $userId,
                'completion_notes' => \DB::raw("CASE WHEN completion_notes IS NULL OR completion_notes = '' THEN 'Completed via web Done Job' ELSE completion_notes END"),
                'updated_by' => $userId,
                'updated_at' => $now,
            ], \App\Models\JobScheduleRoom::supportsCompletionSource()
                // UAT 24 Nov 2026: kolom "Done" di tab Rental & Team.
                ? ['completion_source' => \App\Models\JobScheduleRoom::SOURCE_WEB]
                : []));

        $webCompletion = app(\App\Services\Operational\JobWebCompletionService::class);
        foreach ($rentalRowsByParent as $entry) {
            $webCompletion->completeRentalRowsWithParent(
                $entry['parent']->fresh(),
                $entry['rows']->map(fn ($row) => $row->fresh())->filter(),
                $userId
            );
        }

        // Item 21 (MARS-CSR/26-12/0001): semua jalur Done web (BA, tombol Done Job, propagasi
        // status, cascade saudara) lewat sini. Job yang ditutup tanpa job_reports sendiri ikut
        // mendapat PIC/TTD dari laporan kunjungan saudaranya (no-op bila belum ada laporan).
        $webCompletion->shareVisitReportWithSiblings($jobSchedule, [$jobSchedule], $userId);
    }

    /**
     * Validate web/admin room completion so room Done cannot skip technician steps.
     *
     * @param JobSchedule $jobSchedule
     * @return bool|array
     */
    private function validateWebRoomCompletion(JobSchedule $jobSchedule)
    {
        $allowedCurrentStatuses = [
            'in_progress',
            'teknisi_sedang_pengerjaan',
            'teknisi_selesai_pengerjaan',
        ];

        if (!in_array($jobSchedule->status, $allowedCurrentStatuses, true)) {
            return [
                'status' => 'error',
                'message' => 'Room hanya bisa di-Done dari web setelah job masuk tahap On Progress Teknisi.',
                'job_number' => $jobSchedule->job_number ?? 'No Job Number',
                'job_id' => $jobSchedule->id,
                'current_status' => $jobSchedule->status,
            ];
        }

        return true;
    }

    /**
     * Batas bawah Tanggal Job: tanggal kontrak (atau tanggal SQ bila Job Advice-nya
     * bersumber dari quotation). Sengaja dibuat mirror dari
     * JobAdviceController::validateJobAdviceSourceDate() supaya aturannya satu bunyi.
     *
     * @return array{date: \Carbon\Carbon, label: string}|null
     */
    private function resolveJobScheduleDateFloor(?\App\Models\JobAdvice $jobAdvice): ?array
    {
        return $jobAdvice?->sourceDateFloor();
    }

    /**
     * Tanggal Job tidak boleh lebih kecil dari tanggal kontrak.
     * Tanggal yang sama dengan tanggal kontrak tetap diperbolehkan.
     *
     * @return string|null pesan error, atau null bila lolos
     */
    private function jobScheduleDateBeforeContractMessage(?\App\Models\JobAdvice $jobAdvice, $scheduleDate): ?string
    {
        if (empty($scheduleDate)) {
            return null;
        }

        $floor = $this->resolveJobScheduleDateFloor($jobAdvice);
        if (!$floor) {
            return null;
        }

        if (\Carbon\Carbon::parse($scheduleDate)->startOfDay()->greaterThanOrEqualTo($floor['date'])) {
            return null;
        }

        return sprintf(
            'Tanggal Job tidak boleh lebih kecil dari tanggal %s (%s).',
            $floor['label'],
            $floor['date']->format('d/m/Y')
        );
    }

    /**
     * Validate if a job schedule is ready for team assignment.
     * Requirements:
     * 1. Job must have a job_number (generated during Material Assign)
     * 2. Material Issue must exist in job-assign-material-issues
     * 
     * @param JobSchedule $jobSchedule
     * @return bool|array Returns true if valid, or array with error details
     */
    private function validateMakeAssignTeam(JobSchedule $jobSchedule, $scheduleDateOverride = null)
    {
        // Tanggal Job tidak boleh mundur dari tanggal kontrak. Dicek paling awal supaya
        // berlaku untuk semua jalur assign, termasuk job tanpa alur material dan re-assign.
        $dateMessage = $this->jobScheduleDateBeforeContractMessage(
            $jobSchedule->jobAdvice,
            $scheduleDateOverride ?: $jobSchedule->schedule_date
        );

        if ($dateMessage) {
            return [
                'status' => 'error',
                'message' => $dateMessage . ' Perbaiki Tanggal Job terlebih dahulu sebelum menugaskan tim.',
                'job_number' => $jobSchedule->job_number ?? 'No Job Number',
                'job_id' => $jobSchedule->id,
            ];
        }

        // QA 23 Nov: job yang seluruh ruangannya di-SUSPEND dari kontrak tidak boleh diberi tim.
        if ($suspendReason = app(\App\Services\Operational\ContractRoomSuspensionService::class)->jobBlockReason($jobSchedule, true)) {
            return [
                'status' => 'error',
                'message' => $suspendReason,
                'job_number' => $jobSchedule->job_number ?? 'No Job Number',
                'job_id' => $jobSchedule->id,
            ];
        }

        // Jobs without material flow can be assigned directly.
        if ($this->jobScheduleSkipsMaterialAssignment($jobSchedule)) {
            return true;
        }

        // MOM: Status assign_materialor barang_dipersiapkan must reach barang_siap_diambil first
        if (in_array($jobSchedule->status, ['assign_material', 'barang_dipersiapkan'])) {
            return [
                'status' => 'error',
                'message' => 'Harap selesaikan material hingga Barang siap diambil, baru Anda dapat memilih tim.',
                'job_number' => $jobSchedule->job_number ?? 'No Job Number',
                'job_id' => $jobSchedule->id
            ];
        }

        // Skip validation for jobs that are already in further progress (re-assignment case)
        if (in_array($jobSchedule->status, ['assign_team', 'barang_siap_diambil', 'barang_diambil', 'teknisi_tiba_dilokasi', 'meninggalkan_lokasi', 'in_progress', 'suspend', 'dpf'])) {
            return true;
        }
        
        // Only validate for new_job and scheduled status
        if (!in_array($jobSchedule->status, ['new_job', 'scheduled'])) {
            return true; // Skip validation for other statuses
        }
        
        // 1. Check if job has job_number (generated during Material Assign)
        if (empty($jobSchedule->job_number)) {
            return [
                'status' => 'error',
                'message' => 'Maaf, Anda belum menyiapkan material. Pilih "Material Assign" terlebih dahulu sebelum menugaskan tim.',
                'job_number' => $jobSchedule->job_number ?? 'No Job Number',
                'job_id' => $jobSchedule->id
            ];
        }
        
        // 2. Check if Material Issue exists via JobAssignSchedule -> JobAssignMaterialIssue
        $hasMaterialIssue = \App\Models\JobAssignMaterialIssue::whereHas('jobAssignSchedule', function($q) use ($jobSchedule) {
            $q->where('job_schedule_id', $jobSchedule->id);
        })->exists();
        
        if (!$hasMaterialIssue) {
            return [
                'status' => 'error',
                'message' => 'Maaf, Anda belum menyiapkan material. Pilih "Material Assign" terlebih dahulu sebelum menugaskan tim.',
                'job_number' => $jobSchedule->job_number ?? 'No Job Number',
                'job_id' => $jobSchedule->id
            ];
        }
        
        return true;
    }

    /**
     * Print CSR for selected job schedules.
     *
     * @param Request $request
     * @return \Illuminate\Http\Response
     */
    public function printCsr(Request $request)
    {
        $ids = explode(',', $request->input('ids', ''));
        $viewMode = $request->input('view_mode', 'job');
        
        if (empty($ids) || (count($ids) === 1 && empty($ids[0]))) {
            return response()->json(['status' => 'error', 'message' => 'No IDs provided'], 400);
        }

        $selectedRoomIds = null;
        $targetJobNumbers = [];
        $targetJobIds = collect();

        if ($viewMode === 'room') {
            // User selected specific rooms. Only print those specific rooms.
            $selectedRoomIds = $ids;
            $roomJobQuery = \App\Models\JobScheduleRoom::whereIn('job_schedule_rooms.id', $ids)
                ->join('job_schedules', 'job_schedule_rooms.job_schedule_id', '=', 'job_schedules.id')
                ->select('job_schedules.id', 'job_schedules.job_number')
                ->get();

            $targetJobIds = $roomJobQuery->pluck('id')->filter()->unique()->values();
            $targetJobNumbers = $roomJobQuery->pluck('job_number')
                ->filter()
                ->unique();
        } else {
            // User selected Job Groups. Fetch the whole group (siblings).
            $selectedJobs = JobSchedule::whereIn('id', $ids)->get(['id', 'job_number']);
            $targetJobIds = $selectedJobs->pluck('id')->filter()->unique()->values();
            $targetJobNumbers = $selectedJobs->pluck('job_number')->filter()->unique();
        }

        // Fetch jobs - ensure we check validity again for security
        $jobs = JobSchedule::with([
            'jobAdvice.customer', 
            'jobAdvice.contract',
            'building.city',
            'building.province',
            'building.district',
            'building.subdistrict',
            'assignedTechnician',
            'jobAssignSchedules.team',
            // UAT 24 Nov 2026: nama petugas, TTD PIC, SQ No untuk IF, rental alias SQ.
            'jobAssignSchedules.team.users',
            'jobReports',
            'jobAdvice.quotation',
            'jobScheduleRooms.rentals.jobAdviceRoom.contractRental',
            'jobScheduleRooms.rentals.jobAdviceRoom.quotationDetail',
            'jobScheduleRooms.jobAdviceRoom.contractRental',
            'jobScheduleRooms.jobAdviceRoom.quotationDetail',
            'jobScheduleRooms.room',
            'jobScheduleRooms.rentals.jobAdviceRoom.rentalProduct.rentalDetails.productCategory',
            'jobScheduleRooms.rentals.jobAdviceRoom.rentalProduct.rentalDetails.productType',
            'jobScheduleRooms.rentals.jobAdviceRoom.rentalProduct.rentalDetails.masterProduct.productCategory',
            'jobScheduleRooms.rentals.jobAdviceRoom.rentalProduct.rentalDetails.masterProduct.productType',
            'jobScheduleRooms.jobAdviceRoom.rentalProduct.rentalDetails.productCategory',
            'jobScheduleRooms.jobAdviceRoom.rentalProduct.rentalDetails.productType',
            'jobScheduleRooms.jobAdviceRoom.rentalProduct.rentalDetails.masterProduct.productCategory',
            'jobScheduleRooms.jobAdviceRoom.rentalProduct.rentalDetails.masterProduct.productType',
        ])
            ->where(function ($query) use ($targetJobIds, $targetJobNumbers) {
                if ($targetJobIds->isNotEmpty()) {
                    $query->whereIn('id', $targetJobIds);
                }

                if ($targetJobNumbers->isNotEmpty()) {
                    $query->orWhereIn('job_number', $targetJobNumbers);
                }
            })
            ->whereNotIn('status', ['cancelled', 'terminated'])
            ->get();

    if ($jobs->isEmpty()) {
         return response('No valid jobs found to print.', 404);
    }

    // Group by Job Number
    $groupedJobs = $jobs->groupBy(fn ($job) => $job->job_number ?: 'JOB-' . $job->id);

    // Note: View will be created in next step
    $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('operational.job-schedules.pdf-csr', compact('groupedJobs', 'selectedRoomIds'));
        $pdf->setPaper('a4', 'portrait');

        return $pdf->stream('CSR_Report_' . date('Ymd_His') . '.pdf');
    }
}
