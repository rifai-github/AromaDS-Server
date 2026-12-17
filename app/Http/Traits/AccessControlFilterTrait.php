<?php

namespace App\Http\Traits;

use App\Models\User;
use App\Services\AccessControlService;
use Illuminate\Support\Facades\Auth;

trait AccessControlFilterTrait
{
    protected function hasUnrestrictedAccessControlData(User $user): bool
    {
        if (\Illuminate\Support\Facades\Schema::hasTable('roles')) {
            if ($user->hasRole('super_admin') || $user->hasManagementBypassRole() || $user->hasRole('Admin')) {
                return true;
            }
        }

        $hasAccessLevelsTable = \Illuminate\Support\Facades\Schema::hasTable('user_access_levels');

        // Kolom lama users.data_restriction = 'none' (diisi import Catalyst untuk semua user)
        // berarti "tanpa batasan". Dulu dicek paling awal, sehingga Hirarki Data yang diatur
        // eksplisit (mis. Branch = Bali) tidak pernah berlaku dan user tetap melihat data
        // Jakarta/Makassar (UAT 17 Nov). Pengaturan Hirarki Data yang aktif sekarang menang.
        if (($user->data_restriction ?? null) === 'none') {
            $hasExplicitHierarchy = $hasAccessLevelsTable
                && $user->accessLevels()->where('is_active', true)->exists();

            if (! $hasExplicitHierarchy) {
                return true;
            }
        }

        if (! $hasAccessLevelsTable) {
            return false;
        }

        return $user->accessLevels()
            ->where('access_type', 'company')
            ->where('is_active', true)
            ->exists();
    }

    /**
     * Kolom branch hanya dipakai bila user punya Hirarki Data tipe Branch yang AKTIF.
     *
     * QA 23 Nov: Quotation/Contract dulu memanggil filter dengan branchField null, jadi user
     * ber-Hirarki "Branch: Balikpapan, MANADO" hanya melihat datanya sendiri. Fallback
     * users.branch_id di applyAccessControlFilter sengaja TIDAK dipakai untuk halaman ini
     * (tanpa hirarki tetap "hanya data sendiri").
     */
    protected function explicitBranchAccessField(?string $branchField, $user = null): ?string
    {
        $user = $user ?: Auth::user();

        if (! $user || ! $branchField || ! \Illuminate\Support\Facades\Schema::hasTable('user_access_levels')) {
            return null;
        }

        return $user->accessLevels()
            ->where('access_type', 'branch')
            ->where('is_active', true)
            ->exists() ? $branchField : null;
    }

    /**
     * Apply access control filter to query
     * Default: Jika tidak set hirarki, hanya bisa lihat data sendiri
     */
    protected function applyAccessControlFilter($query, $user = null, $createdByField = 'created_by', $marketingField = 'marketing_id', $branchField = 'branch_id', $extraAccessLogic = null, $warehouseField = 'warehouse_id')
    {
        if (!$user) {
            $user = Auth::user();
        }

        // Check if user has unrestricted access (Management/Admin/company access)
        if ($this->hasUnrestrictedAccessControlData($user)) {
            return $query;
        }

        // Beri nama tabel: daftar yang diurutkan lewat join (Pipeline, Contract) punya created_by ganda.
        $createdByField = $query->qualifyColumn($createdByField);
        $marketingField = $marketingField ? $query->qualifyColumn($marketingField) : $marketingField;

        // Keputusan klien 26 Nov 2026: Hirarki Data tipe Cabang adalah BATAS, bukan tambahan.
        // User yang di-set "Cabang: Bali" hanya melihat data cabang Bali — data cabang Bandung
        // tidak muncul walau ia sendiri yang membuatnya. Dulu cabang di-OR dengan data
        // sendiri/bawahan, jadi data cabang lain tetap terlihat.
        $explicitBranchIds = $branchField ? $this->explicitAccessBranchIds($user) : [];
        if (! empty($explicitBranchIds)) {
            return $this->applyStrictBranchFilter($query, $user, $explicitBranchIds, $createdByField, $marketingField, $branchField, $extraAccessLogic, $warehouseField);
        }

        // Check default restriction (None)
        $noneAccess = $user->accessLevels()
            ->where('access_type', 'none')
            ->where('is_active', true)
            ->first();

        // Check Branch Access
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
        } else {
            // No explicit branch AccessLevel row configured for this user. The
            // "Multi-Branch" user assignment page (BranchUserController) can assign
            // several branches via the branch_user pivot, but it only stamps the
            // *primary* one onto users.branch_id (for backward compatibility) -
            // so prefer the full pivot assignment when it exists.
            $assignedBranchIds = \Illuminate\Support\Facades\Schema::hasTable('branch_user')
                ? \Illuminate\Support\Facades\DB::table('branch_user')
                    ->where('user_id', $user->id)
                    ->pluck('branch_id')
                    ->toArray()
                : [];

            if (! empty($assignedBranchIds)) {
                $branchIds = $assignedBranchIds;
            } elseif ($user->branch_id) {
                // Fall back to their own users.branch_id so they can at least see
                // data scoped to their own branch/warehouse - mirrors
                // InventoryTransfer::userCanActForWarehouse(), which already treats
                // users.branch_id as authoritative for warehouse transfer actions.
                $branchIds = [$user->branch_id];
            }
        }
        
        // Get all user IDs that this user can access (Hierarchy + Peer)
        // If None access, this returns only own ID.
        $accessibleUserIds = $this->dataAccessibleUserIds($user);

        // Warehouse Management & Admin Logic
        // If user is a manager or admin of any warehouse, they should see all data in that warehouse
        $managedWarehouseIds = \App\Models\Warehouse::where(function($q) use ($user) {
                $q->where('manager', $user->id)
                  ->orWhereHas('admins', function($sq) use ($user) {
                      $sq->where('user_id', $user->id);
                  });
            })
            ->where('is_active', true)
            ->pluck('id')
            ->toArray();

        // Apply Logic Group
        // We wrap Standard Logic and Extra Logic in a container Closure to ensure they are OR-ed correctly within the AND constraint of the main query
        $query->where(function($containerQ) use ($accessibleUserIds, $createdByField, $marketingField, $branchIds, $branchField, $extraAccessLogic, $noneAccess, $managedWarehouseIds, $warehouseField) {
            
            // 1. Standard Logic (Hierarchy / Branch / Peer / Own)
            $containerQ->where(function($q) use ($accessibleUserIds, $createdByField, $marketingField, $branchIds, $branchField, $noneAccess, $managedWarehouseIds, $warehouseField) {
                
                 if ($noneAccess) {
                     // None Access Strict: Only Created By (or Marketing Field)
                     $q->where($createdByField, $accessibleUserIds[0]); // accessibleUserIds only has own ID
                     if ($marketingField && $marketingField !== $createdByField) {
                        $q->orWhere($marketingField, $accessibleUserIds[0]);
                     }
                 } else {
                     // Normal Logic (Hierarchy, Peer, Branch)
                     $q->whereIn($createdByField, $accessibleUserIds);
                    
                     // If marketing field exists and is different from created_by, also filter by it
                     if ($marketingField && $marketingField !== $createdByField) {
                        $q->orWhereIn($marketingField, $accessibleUserIds);
                     }

                     // Branch Hierarchy Logic
                     if (!empty($branchIds) && $branchField) {
                         if (str_contains($branchField, '.')) {
                             // Handle relationship-based branch check (e.g. 'warehouse.branch_id' or 'assignedTo.branch_id')
                             [$relation, $column] = explode('.', $branchField, 2);
                             $q->orWhereHas($relation, function($sq) use ($column, $branchIds) {
                                 $sq->whereIn($column, $branchIds);
                             });
                         } else {
                             // Handle direct column check
                             $table = $q->getModel()->getTable();
                             $q->orWhereIn($table . '.' . $branchField, $branchIds);
                         }
                     }
                 }

                 // 2. Warehouse Manager Logic (Implicitly OR-ed)
                 if (!empty($managedWarehouseIds) && $warehouseField) {
                    if (str_contains($warehouseField, '.')) {
                        [$relation, $column] = explode('.', $warehouseField, 2);
                        $q->orWhereHas($relation, function($sq) use ($column, $managedWarehouseIds) {
                            $sq->whereIn($column, $managedWarehouseIds);
                        });
                    } else {
                        $table = $q->getModel()->getTable();
                        $q->orWhereIn($table . '.' . $warehouseField, $managedWarehouseIds);
                    }
                 }
            });

            // 2. Extra Custom Logic (e.g. Team Access)
            // Executed as an OR condition to the Standard Logic
            if ($extraAccessLogic) {
                $extraAccessLogic($containerQ);
            }
        });

        return $query;
    }

    /**
     * Filter untuk user ber-Hirarki Data Cabang (keputusan klien 26 Nov 2026):
     *  - data yang cabangnya termasuk cabang yang dipilih: terlihat (siapa pun pembuatnya);
     *  - data TANPA cabang: hanya terlihat oleh pembuatnya / bawahannya (perilaku lama);
     *  - data cabang lain: tidak terlihat, kecuali user itu JUGA di-set Hierarki/Peer, maka data
     *    bawahan/peer (dan miliknya sendiri) ikut terlihat di cabang mana pun (Pak Hengky & DR
     *    17 Des 2026, kasus Indra Setiawan);
     *  - akses khusus modul (gudang yang dikelola, logika tambahan seperti tim job) tetap berlaku.
     */
    protected function applyStrictBranchFilter($query, User $user, array $branchIds, $createdByField, $marketingField, string $branchField, $extraAccessLogic, $warehouseField)
    {
        $accessibleUserIds = $this->dataAccessibleUserIds($user);
        $teamUserIds = $this->explicitTeamUserIds($user);
        $managedWarehouseIds = \App\Models\Warehouse::where(function ($q) use ($user) {
            $q->where('manager', $user->id)
                ->orWhereHas('admins', fn ($sq) => $sq->where('user_id', $user->id));
        })
            ->where('is_active', true)
            ->pluck('id')
            ->toArray();

        $query->where(function ($containerQ) use ($branchIds, $branchField, $accessibleUserIds, $teamUserIds, $createdByField, $marketingField, $extraAccessLogic, $managedWarehouseIds, $warehouseField) {
            $containerQ->where(function ($q) use ($branchIds, $branchField, $accessibleUserIds, $teamUserIds, $createdByField, $marketingField, $managedWarehouseIds, $warehouseField) {
                $ownedBy = fn (array $userIds) => function ($creatorQ) use ($userIds, $createdByField, $marketingField) {
                    $creatorQ->whereIn($createdByField, $userIds);
                    if ($marketingField && $marketingField !== $createdByField) {
                        $creatorQ->orWhereIn($marketingField, $userIds);
                    }
                };
                $ownRecord = fn ($ownQ) => $ownQ->where($ownedBy($accessibleUserIds));

                if (str_contains($branchField, '.')) {
                    [$relation, $column] = explode('.', $branchField, 2);
                    $q->whereHas($relation, fn ($sq) => $sq->whereIn($column, $branchIds))
                        ->orWhere(function ($noBranchQ) use ($relation, $column, $ownRecord) {
                            $noBranchQ->where(function ($missing) use ($relation, $column) {
                                $missing->whereDoesntHave($relation)
                                    ->orWhereHas($relation, fn ($sq) => $sq->whereNull($column));
                            });
                            $ownRecord($noBranchQ);
                        });
                } else {
                    $table = $q->getModel()->getTable();
                    $q->whereIn($table.'.'.$branchField, $branchIds)
                        ->orWhere(function ($noBranchQ) use ($table, $branchField, $ownRecord) {
                            $noBranchQ->whereNull($table.'.'.$branchField);
                            $ownRecord($noBranchQ);
                        });
                }

                if (! empty($teamUserIds)) {
                    $q->orWhere($ownedBy($teamUserIds));
                }

                if (! empty($managedWarehouseIds) && $warehouseField) {
                    if (str_contains($warehouseField, '.')) {
                        [$relation, $column] = explode('.', $warehouseField, 2);
                        $q->orWhereHas($relation, fn ($sq) => $sq->whereIn($column, $managedWarehouseIds));
                    } else {
                        $q->orWhereIn($q->getModel()->getTable().'.'.$warehouseField, $managedWarehouseIds);
                    }
                }
            });

            if ($extraAccessLogic) {
                $extraAccessLogic($containerQ);
            }
        });

        return $query;
    }

    /**
     * Apply the same user hierarchy to Contract queries.
     */
    protected function applyContractAccessControlFilter($query, $user = null, $createdByField = 'created_by', $marketingField = 'marketing_id')
    {
        if (!$user) {
            $user = Auth::user();
        }

        if ($this->hasUnrestrictedAccessControlData($user)) {
            return $query;
        }

        $accessibleUserIds = $this->getAccessibleUserIds($user);

        return $query->where(function ($q) use ($accessibleUserIds, $createdByField, $marketingField) {
            $q->whereIn($createdByField, $accessibleUserIds);

            if ($marketingField && $marketingField !== $createdByField) {
                $q->orWhereIn($marketingField, $accessibleUserIds);
            }
        });
    }

    /**
     * Apply hierarchy to records that belong to a contract.
     */
    protected function applyContractRelatedAccessControlFilter($query, $user = null, $contractRelation = 'contract', $createdByField = 'created_by', bool $withBranchAccess = false)
    {
        if (!$user) {
            $user = Auth::user();
        }

        if ($this->hasUnrestrictedAccessControlData($user)) {
            return $query;
        }

        $accessibleUserIds = $this->getAccessibleUserIds($user);

        // Hirarki Data tipe Branch (eksplisit): kontrak yang quotation-nya di cabang itu ikut terlihat.
        $branchIds = $withBranchAccess ? $this->explicitAccessBranchIds($user) : [];

        // Keputusan klien 26 Nov 2026: cabang adalah BATAS. Kontrak cabang lain tidak terlihat;
        // kontrak tanpa cabang hanya oleh pembuatnya/marketingnya.
        if (! empty($branchIds)) {
            $teamUserIds = $this->explicitTeamUserIds($user);

            return $query->where(function ($q) use ($accessibleUserIds, $teamUserIds, $contractRelation, $branchIds) {
                if (! empty($teamUserIds)) {
                    $q->whereHas($contractRelation, fn ($contractQuery) => $contractQuery->where(fn ($ownerQ) => $ownerQ
                        ->whereIn('created_by', $teamUserIds)
                        ->orWhereIn('marketing_id', $teamUserIds)));
                }

                $q->orWhereHas($contractRelation.'.quotation', fn ($quotationQuery) => $quotationQuery->whereIn('branch_id', $branchIds))
                    ->orWhere(function ($noBranchQ) use ($accessibleUserIds, $contractRelation) {
                        $noBranchQ->whereDoesntHave($contractRelation.'.quotation', fn ($quotationQuery) => $quotationQuery->whereNotNull('branch_id'))
                            ->whereHas($contractRelation, function ($contractQuery) use ($accessibleUserIds) {
                                $contractQuery->whereIn('created_by', $accessibleUserIds)
                                    ->orWhereIn('marketing_id', $accessibleUserIds);
                            });
                    });
            });
        }

        return $query->where(function ($q) use ($accessibleUserIds, $contractRelation, $createdByField, $branchIds) {
            if ($createdByField) {
                $q->whereIn($createdByField, $accessibleUserIds);
            }

            $method = $createdByField ? 'orWhereHas' : 'whereHas';
            $q->{$method}($contractRelation, function ($contractQuery) use ($accessibleUserIds) {
                $contractQuery->whereIn('created_by', $accessibleUserIds)
                    ->orWhereIn('marketing_id', $accessibleUserIds);
            });

            if (! empty($branchIds)) {
                $q->orWhereHas($contractRelation.'.quotation', function ($quotationQuery) use ($branchIds) {
                    $quotationQuery->whereIn('branch_id', $branchIds);
                });
            }
        });
    }

    /**
     * Cabang dari Hirarki Data tipe Branch yang aktif (kosong bila user tak punya baris itu).
     */
    protected function explicitAccessBranchIds($user = null): array
    {
        $user = $user ?: Auth::user();

        if (! $user || ! \Illuminate\Support\Facades\Schema::hasTable('user_access_levels')) {
            return [];
        }

        $branchAccess = $user->accessLevels()
            ->where('access_type', 'branch')
            ->where('is_active', true)
            ->first();

        if (! $branchAccess) {
            return [];
        }

        $ids = ($branchAccess->access_config ?? [])['allowed_branches'] ?? [];
        if (empty($ids) && $user->branch_id) {
            $ids = [$user->branch_id];
        }

        return array_values(array_filter(array_map('intval', (array) $ids)));
    }

    /**
     * User + bawahan/peer-nya bila Hierarki atau Peer di-set aktif bersama Hirarki Cabang; kosong
     * bila hanya Cabang yang di-set (Cabang tetap batas, keputusan 26 Nov 2026).
     *
     * @return array<int, int>
     */
    private function explicitTeamUserIds(User $user): array
    {
        $hasTeamAccess = $user->accessLevels()
            ->whereIn('access_type', ['hierarchical', 'peer'])
            ->where('is_active', true)
            ->exists();

        return $hasTeamAccess ? array_values(array_map('intval', $this->getAccessibleUserIds($user))) : [];
    }

    /**
     * Apply hierarchy to User dropdowns. Returns all active users for unrestricted access.
     */
    protected function applyAccessibleUserFilter($query, $user = null, $userIdField = 'id')
    {
        if (!$user) {
            $user = Auth::user();
        }

        if ($this->hasUnrestrictedAccessControlData($user)) {
            return $query;
        }

        return $query->whereIn($userIdField, $this->accessibleUserIdsForUserPicker($user));
    }

    /**
     * User yang boleh dipilih di dropdown user (Marketing SQ, filter Quotation, Komisi, Target).
     *
     * Hirarki Data tipe Cabang adalah BATAS (keputusan klien 26 Nov 2026): semua user yang
     * cabang utamanya (users.branch_id) termasuk cabang itu, ditambah diri sendiri. QA 3 Des
     * 2026: Cindy01 (Hirarki Cabang Surabaya) hanya melihat namanya sendiri di Marketing SQ,
     * padahal seharusnya semua sales Surabaya. Pivot branch_user sengaja tidak dipakai:
     * isinya staf HO yang ditugaskan ke banyak cabang sekaligus.
     *
     * Tanpa Hirarki Cabang: diri sendiri + bawahan + peer (getAccessibleUserIds).
     *
     * Hirarki Cabang DAN Hirarki atasan->bawahan sekaligus: gabungan keduanya (tim 7 Des 2026:
     * admin Tiwi = Hirarki Edward + Cabang Lampung/Padang/Palembang; Edward & bawahannya
     * berkantor Jakarta sehingga hilang dari dropdown, dan survey dengan marketing bawahan
     * Edward ditolak saat disimpan). Sama dengan dataAccessibleUserIds untuk data.
     *
     * @return array<int, int>
     */
    protected function accessibleUserIdsForUserPicker(User $user): array
    {
        $ids = array_map('intval', $this->getAccessibleUserIds($user));
        $branchIds = $this->explicitAccessBranchIds($user);

        if (! empty($branchIds)) {
            $ids = array_merge($ids, User::query()->whereIn('branch_id', $branchIds)->pluck('id')->map(fn ($id) => (int) $id)->all());
        }

        $ids[] = (int) $user->id;

        return array_values(array_unique($ids));
    }

    /**
     * Boleh tidaknya $marketingId dipilih/disimpan oleh $user: sama dengan isi dropdown user
     * (applyAccessibleUserFilter). $currentId = nilai yang sudah tersimpan di data yang diedit;
     * nilai lama itu tetap boleh walau di luar daftar, supaya data lama tidak ditolak/berubah.
     */
    protected function canPickAccessibleUser($user, $marketingId, $currentId = null): bool
    {
        if (! $marketingId) {
            return false;
        }

        if ($currentId && (int) $marketingId === (int) $currentId) {
            return true;
        }

        $user = $user ?: Auth::user();
        if (! $user) {
            return false;
        }

        if ($this->hasUnrestrictedAccessControlData($user)) {
            return true;
        }

        return in_array((int) $marketingId, $this->accessibleUserIdsForUserPicker($user), true);
    }

    /**
     * Customer yang boleh dilihat user: dibuat/diubah user itu atau bawahannya, ATAU punya
     * SQ/kontrak dengan marketing user itu atau bawahannya. Admin/Management/Hirarki
     * Perusahaan tetap tanpa batas (applyAccessControlFilter). Dipakai Master Customer dan
     * pilihan customer di Survey Wizard step 2 (QA 3 Des 2026: akun marketing baru melihat
     * semua customer di survey).
     */
    protected function applyCustomerAccessFilter($query, $user)
    {
        $accessibleMarketingIds = $this->dataAccessibleUserIds($user);

        return $this->applyAccessControlFilter($query, $user, 'created_by', 'updated_by', null, function ($q) use ($accessibleMarketingIds) {
            $q->orWhereHas('quotations', fn ($sq) => $sq->whereIn('marketing_id', $accessibleMarketingIds))
                ->orWhereHas('contracts', fn ($sq) => $sq->whereIn('marketing_id', $accessibleMarketingIds));
        }, null);
    }

    /**
     * Pemilik data (created_by / marketing) yang datanya boleh dilihat: getAccessibleUserIds
     * ditambah semua user yang cabang utamanya (users.branch_id) termasuk Hirarki Data Cabang.
     *
     * QA 3 Des 2026 (Cindy01, Hirarki Cabang Surabaya): menu Survey, Master Customer dan
     * Customer Contact kosong. Cabang gedung (buildings.branch_id) di prod masih kosong semua
     * dan customer tidak punya kolom cabang, jadi "data cabang Surabaya" = data yang dibuat /
     * dipegang user cabang Surabaya. Hirarki "none" (hanya data sendiri) tetap menang.
     *
     * @return array<int, int>
     */
    protected function dataAccessibleUserIds(User $user): array
    {
        $ids = array_values(array_map('intval', $this->getAccessibleUserIds($user)));

        $hasNoneAccess = \Illuminate\Support\Facades\Schema::hasTable('user_access_levels')
            && $user->accessLevels()->where('access_type', 'none')->where('is_active', true)->exists();
        $branchIds = $hasNoneAccess ? [] : $this->explicitAccessBranchIds($user);

        if (! empty($branchIds)) {
            $ids = array_merge($ids, User::query()->whereIn('branch_id', $branchIds)->pluck('id')->map(fn ($id) => (int) $id)->all());
        }

        return array_values(array_unique($ids));
    }

    /**
     * Get all user IDs that the current user can access
     * Default: Hanya user sendiri jika tidak set hirarki
     */
    protected function getAccessibleUserIds(User $user)
    {
        $accessibleIds = [$user->id]; // Default: hanya user sendiri

        if (! \Illuminate\Support\Facades\Schema::hasTable('user_access_levels')) {
            return $accessibleIds;
        }
        
        // Check if user has "none" access level (explicitly set to only own data)
        $noneAccess = $user->accessLevels()
            ->where('access_type', 'none')
            ->where('is_active', true)
            ->first();
        
        if ($noneAccess) {
            // User explicitly set to "none" - hanya data sendiri
            return [$user->id];
        }
        
        // Check if user has hierarchical access level set
        $hierarchicalAccess = $user->accessLevels()
            ->where('access_type', 'hierarchical')
            ->where('is_active', true)
            ->first();
        
        if ($hierarchicalAccess) {
            // Get all subordinate IDs recursively
            $accessControlService = app(AccessControlService::class);
            $subordinateIds = $accessControlService->getAllSubordinateIds($user);
            $accessibleIds = array_merge($accessibleIds, $subordinateIds);
        }
        
        // Check peer access
        $peerAccess = $user->accessLevels()
            ->where('access_type', 'peer')
            ->where('is_active', true)
            ->first();
        
        if ($peerAccess) {
            $config = $peerAccess->access_config ?? [];
            $peerUsers = $config['peer_users'] ?? [];
            $accessibleIds = array_merge($accessibleIds, $peerUsers);

            // Tim 7 Des 2026: Indah (Peer: Tjen Maria) membuat SQ/survey untuk Fahrul, bawahan
            // Maria, dan ditolak. Peer ikut membuka bawahan peer itu (rekursif), sama seperti
            // Hirarki membuka bawahan dari bawahan.
            $accessControlService = $accessControlService ?? app(AccessControlService::class);
            foreach (User::whereIn('id', $peerUsers)->get() as $peer) {
                $accessibleIds = array_merge($accessibleIds, $accessControlService->getAllSubordinateIds($peer));
            }
        }
        
        // Remove duplicates
        $accessibleIds = array_unique($accessibleIds);
        
        return $accessibleIds;
    }
}

