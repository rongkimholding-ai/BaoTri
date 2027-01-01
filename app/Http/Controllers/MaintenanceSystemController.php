<?php

namespace App\Http\Controllers;

use App\Http\Requests\ChangeMaintenanceSystemStatusRequest;
use App\Http\Requests\StoreMaintenanceSystemRequest;
use App\Http\Requests\UpdateMaintenanceSystemRequest;
use App\Mail\MaintenanceSystemAcceptanceMail;
use App\Mail\MaintenanceSystemBuyerMail;
use App\Mail\MaintenanceSystemCompletedMail;
use App\Mail\MaintenanceSystemReminderMail;
use App\Models\MaintenanceSystem;
use App\Models\MaintenanceSystemLog;
use App\Services\MaintenanceSystemStatusService;
use App\Services\SlaCalculatorService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class MaintenanceSystemController extends Controller
{
    public function index(Request $request)
    {
        session(['current_module' => 'system']);
        $user = auth()->user();
        $roles = collect($user->getRoleNames())->map(fn($r) => strtolower($r))->toArray();
        $email = strtolower($user->email);
        $fullViewUsers = collect(config('special_user.full_view', []))->map(fn($u) => strtolower($u))->toArray();
        $baseQuery = MaintenanceSystem::query();

        // Kiểm soát quyền truy cập theo vai trò
        if (!in_array('admin', $roles) && !in_array($email, $fullViewUsers) && !in_array('manager', $roles)) {
            if (in_array('technician_system', $roles)) {
                $baseQuery->where(function ($q) use ($email) {
                    $q->whereRaw('LOWER(TRIM(technician_email)) = ?', [$email])
                        ->orWhereRaw('LOWER(TRIM(created_by)) = ?', [$email])
                        ->orWhereNull('technician_email')
                        ->orWhereRaw("TRIM(technician_email) = ''");
                });
            } elseif (in_array('user', $roles)) {
                $baseQuery->where(function ($q) use ($email) {
                    $q->whereRaw('LOWER(TRIM(branch_email)) = ?', [$email])
                        ->orWhereRaw('LOWER(TRIM(created_by)) = ?', [$email]);
                });
            } elseif (in_array('viewer', $roles)) {
                $baseQuery->whereRaw('LOWER(TRIM(created_by)) = ?', [$email]);
            }
        }

        // Default filter dates
        $defaultFromDate = Carbon::now()->startOfMonth()->format('Y-m-d');
        $defaultToDate = Carbon::now()->endOfMonth()->format('Y-m-d');

        // Filter definition
        $filters = [
            'from_date' => fn($q, $v) => $q->where('request_date', '>=', Carbon::parse($v ?: $defaultFromDate)->startOfDay()),
            'to_date' => fn($q, $v) => $q->where('request_date', '<=', Carbon::parse($v ?: $defaultToDate)->endOfDay()),
            'from_date_completed' => fn($q, $v) => $v ? $q->where('actual_completion_date', '>=', Carbon::parse($v)->startOfDay()) : $q,
            'to_date_completed' => fn($q, $v) => $v ? $q->where('actual_completion_date', '<=', Carbon::parse($v)->endOfDay()) : $q,
            'branch_code'      => fn($q, $v) => $v ? $q->where('branch_code', 'like', "%$v%") : $q,
            'branch_name'      => fn($q, $v) => $v ? $q->where('branch_name', 'like', "%$v%") : $q,
            'technician_email' => fn($q, $v) => $v ? $q->where('technician_email', 'like', "%$v%") : $q,
            'status'           => fn($q, $v) => $v ? $q->where('status', $v) : $q,
            'id'               => fn($q, $v) => $v ? $q->where('id', $v) : $q,
        ];

        foreach ($filters as $field => $apply) {
            $value = in_array($field, ['from_date', 'to_date']) ? $request->input($field) : $request->get($field);
            if ((in_array($field, ['from_date', 'to_date'])) || $request->filled($field)) {
                $apply($baseQuery, $value);
            }
        }

        // Trạng thái/Status
        $completedStatus = 'COMPLETED';
        $latedStatus = 'LATED';
        $newStatus = 'NEW';

        // Chuẩn bị hàm clone query ngắn gọn
        $cloneQuery = fn() => (clone $baseQuery);

        // Tìm kiếm theo keyword
        $applyKeyword = function ($query) use ($request) {
            if ($request->filled('keyword')) {
                $kw = trim($request->keyword);
                $query->where(function ($q) use ($kw) {
                    $q->where('issue_code', 'like', "%{$kw}%")
                        ->orWhere('issue_name', 'like', "%{$kw}%")
                        ->orWhere('branch_code', 'like', "%{$kw}%")
                        ->orWhere('branch_name', 'like', "%{$kw}%")
                        ->orWhere('technician_name', 'like', "%{$kw}%")
                        ->orWhere('technician_email', 'like', "%{$kw}%");
                });
            }
            return $query;
        };

        // allRequests
        $allRequests = $applyKeyword($cloneQuery())
            ->orderByDesc('request_date')
            ->paginate(20, ['*'], 'all_page')
            ->withQueryString();

        // processingRequests
        $processingRequests = $applyKeyword(
            $cloneQuery()->whereNotIn('status', [$completedStatus, $latedStatus, $newStatus])
        )
            ->orderByDesc('request_date')
            ->paginate(20, ['*'], 'processing_page')
            ->withQueryString();

        // completedRequests
        $completedRequests = $applyKeyword(
            $cloneQuery()->where('is_confirmed', true)
        )
            ->orderByDesc('request_date')
            ->paginate(20, ['*'], 'completed_page')
            ->withQueryString();

        // Counts - đồng bộ điều kiện với danh sách hiển thị
        // Tổng số công việc
        $totalCount = $applyKeyword(
            $cloneQuery()
        )->count();

        // Số công việc đang xử lý
        // Bao gồm cả công việc chưa được gán kỹ thuật viên
        $processingCount = $applyKeyword(
            $cloneQuery()->whereNotIn('status', [
                $completedStatus,
                $latedStatus,
                $newStatus
            ])
        )->count();

        // Số công việc đã nghiệm thu
        $completedCount = $applyKeyword(
            $cloneQuery()->where('is_confirmed', true)
        )->count();

        $stores = $this->getData();
        $techs = method_exists($this, 'getTechnicianData') ? $this->getTechnicianData() : [];

        return view('system.index', compact(
            'allRequests',
            'processingRequests',
            'completedRequests',
            'stores',
            'techs',
            'totalCount',
            'processingCount',
            'completedCount'
        ));
    }

    public function create()
    {
        $data = [
            'stores'     => $this->getData(),
            'techs'      => $this->getTechnicianData(),
        ];
        return view('system.modals.create', $data);
    }

    public function store(StoreMaintenanceSystemRequest $request)
    {
        // dd($request->all());
        $data = $request->validated();
        $requestDate = now();

        // Theo migration: created_by, request_date, status thuộc trường; không có created_at custom
        $data['created_by'] = auth()->user()->email ?? null;
        $data['request_date'] = $requestDate;
        $data['status'] = 'NEW';
        // Nếu ngày request_date là thứ 7 hoặc Chủ Nhật (cuối tuần) thì bật các flag tương ứng
        $weekday = Carbon::parse($requestDate)->dayOfWeekIso; // 6: Thứ 7, 7: CN
        if ($weekday == 6) {
            $data['include_saturday'] = true;
        }
        if ($weekday == 7) {
            $data['include_sunday'] = true;
        }

        // Check if current time is outside working hours using BusinessTimeHelper
        if (!\App\Helpers\BusinessTimeHelper::isBusinessTime($requestDate)) {
            $data['is_off_worktime'] = true;
        }

        $maintenanceSystem = MaintenanceSystem::create($data);

        // Upload file đính kèm
        if ($request->hasFile('attachments')) {

            foreach ($request->file('attachments') as $file) {

                $path = $file->store(
                    'maintenance-system/attachments',
                    'public'
                );

                $maintenanceSystem->attachments()->create([
                    'file_name'  => $file->getClientOriginalName(),
                    'file_path'  => $path,
                    'file_type'  => $file->getMimeType(),
                    'file_size'  => $file->getSize(),
                    'created_by' => auth()->user()->email,
                ]);
            }
        }

        $maintenanceSystem->writeLog(
            id: $maintenanceSystem->id,
            action: 'CREATE',
            newStatus: $maintenanceSystem->status,
            note: 'Khởi tạo yêu cầu'
        );

        // Tự động cập nhật sla_status thành PROCESSING sau khi tạo xong và lưu vào logs trạng thái với note là "auto tiếp nhận thực hiện"
        $created = MaintenanceSystem::latest()->first();
        if ($created) {
            $created->status = config('sla_status.code.PROCESSING');
            $created->save();

            $created->writeLog(
                id: $created->id,
                action: 'CHANGE_STATUS',
                newStatus: config('sla_status.code_ht.PROCESSING'),
                note: 'auto tiếp nhận thực hiện'
            );
        }

        // Tự động gửi mail nhắc việc cho kỹ thuật viên khi tạo mới
        if (!empty($maintenanceSystem->technician_email)) {
            try {
                $sendMail = $maintenanceSystem->technician_email;
                \Mail::to($sendMail)->queue(new MaintenanceSystemReminderMail($maintenanceSystem));
            } catch (\Throwable $e) {
                // \Log::error('Failed to send maintenance reminder email', [
                //     'id' => $maintenanceSystem->id,
                //     'email' => $maintenanceSystem->technician_email,
                //     'error' => $e->getMessage(),
                // ]);
                \App\Services\LogService::error('queue',"Failed to queue system reminder email", [
                    'time' => microtime(true),
                    'request_id' => $maintenanceSystem->id,
                    'email' => $maintenanceSystem->technician_email,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return redirect()
            ->route('maintenance-system.index')
            ->with('success', 'Tạo yêu cầu thành công.');
    }

    public function show(MaintenanceSystem $maintenanceSystem)
    {
        $maintenanceSystem->load([
            'images',
            'logs' => function ($query) {
                $query->latest();
            }
        ]);

        $title = 'Chi tiết bảo trì hạ tầng';
        return view(
            'system.show',
            compact('maintenanceSystem','title')
        );
    }

    public function edit(MaintenanceSystem $maintenanceSystem)
    {
        return view(
            'system.modals.edit',
            [
                'maintenanceSystem' => $maintenanceSystem,
                'stores' => $this->getData(),
                'techs'  => $this->getTechnicianData(),
            ]
        );
    }

    public function update(
        UpdateMaintenanceSystemRequest $request,
        MaintenanceSystem $maintenanceSystem
    ) {
        $oldStatus = $maintenanceSystem->status;
        $data = $request->validated();

        // Theo migration: updated_by là trường tùy chỉnh; không có updated_at custom
        $data['updated_by'] = auth()->user()->email ?? null;

        // Nếu trạng thái chuyển sang COMPLETED mà chưa có completed_at mới thêm
        if (
            ($data['status'] ?? $maintenanceSystem->status) === 'COMPLETED'
            && is_null($maintenanceSystem->completed_at)
        ) {
            $data['completed_at'] = now();
            $data['completed_by'] = auth()->user()->email ?? null;
        }

        $maintenanceSystem->update($data);

        $maintenanceSystem->writeLog(
            id: $maintenanceSystem->id,
            action: 'UPDATE',
            oldStatus: $oldStatus,
            newStatus: $maintenanceSystem->status,
            note: 'Cập nhật thông tin'
        );

        return redirect()
            ->route('maintenance-system.index')
            ->with('success', 'Cập nhật thành công.');
    }

    public function changeStatusForm(
        MaintenanceSystem $maintenanceSystem,
        string $status
    )
    {
        $workflow = config('maintenance_system.workflow');

        abort_unless(
            in_array(
                $status,
                $workflow[$maintenanceSystem->status] ?? []
            ),
            404
        );

        return view(
            'system.modals.change-status',
            compact(
                'maintenanceSystem',
                'status'
            )
        );
    }

    public function changeStatus(
        ChangeMaintenanceSystemStatusRequest $request,
        MaintenanceSystem $maintenanceSystem,
        MaintenanceSystemStatusService $service
    )
    {
        return response()->json(
            $service->changeStatus(
                $maintenanceSystem,
                $request
            )
        );

        // cũ
        // $workflow = config('maintenance_system.workflow');
        // $oldStatus = $maintenanceSystem->status;

        // $validated = $request->validate([
        //     'status' => ['required'],
        //     'delay_reason' => ['nullable', 'string'],
        //     'note' => ['nullable', 'string']
        // ]);
        // // dd($validated['status']);

        // if (!in_array(
        //     $validated['status'],
        //     $workflow[$maintenanceSystem->status] ?? []
        // )) {
        //     abort(403);
        // }

        // $data = [
        //     'status' => $validated['status'],
        //     // Theo migration, delay_reason lưu lý do, không phải note
        //     'delay_reason' => $validated['delay_reason'] ?? null,
        //     'updated_by' => auth()->user()->email ?? null,
        // ];

        // // Logic tính toán thời gian, xử lý tương tự Request controller
        // $now = now();

        // switch ($validated['status']) {
        //     case config('sla_status.code_ht.WAITING_CONFIRM'):
        //         $completedAt = $now;
        //         // $data['actual_completion_date'] = $completedAt;
        //         $data['delay_reason'] = '';

        //         $data['actual_duration'] = app(SlaCalculatorService::class)
        //         ->calculate(
        //             $maintenanceSystem,
        //             $completedAt
        //         );
        //         break;
        //     case 'COMPLETED':
        //         if (!$maintenanceSystem->completed_at) {
        //             $data['completed_at'] = $now;
        //             $data['completed_by'] = auth()->user()->email ?? null;
        //         }
               
        //         // Khi hoàn thành thì lý do trễ để rỗng
        //         $data['delay_reason'] = '';
        //         break;
        //     case 'PENDING':
        //     case 'PENDING_CONTRACTOR':
        //         $data['pending_at'] = $now;
        //         break;
        //     case 'CONTINUE_PROCESSING':
        //         $data['processing_at'] = $now;
        //         break;
        //     case 'REOPEN':
        //         // Reset thông tin xác nhận khi reopen, tương tự request controller
        //         $data = array_merge($data, [
        //             'acceptance_result' => null,
        //             'acceptance_note' => null,
        //             'acceptance_confirmed_by' => null,
        //             'completed_at' => null,
        //             'completed_by' => null,
        //         ]);
        //         break;
        //     // Add cases if needed, ví dụ các trạng thái khác
        //     default:
        //         // No extra logic
        //         break;
        // }

        // $maintenanceSystem->update($data);

        // $maintenanceSystem->writeLog(
        //     id: $maintenanceSystem->id,
        //     action: 'CHANGE_STATUS',
        //     oldStatus: $oldStatus,
        //     newStatus: $maintenanceSystem->status,
        //     note: $validated['note'] ?? null
        // );
        
        // $this->afterStatusChanged(
        //     $maintenanceSystem,
        //     $validated['status']
        // );

        // return response()->json([
        //     'success'    => true,
        //     'status' => $maintenanceSystem->status,
        // ]);
    }

    private function afterStatusChanged(
        MaintenanceSystem $maintenanceSystem,
        string $requestStatus,
    ): void {
        if ($requestStatus == config('sla_status.code_ht.WAITING_CONFIRM')) {
            $this->autoConfirm($maintenanceSystem);
        }
    
        // Gửi mail
        $this->handleSendMail(
            $maintenanceSystem,
            $requestStatus
        );
    }

    /**
     * Admin can change status to any value (without workflow constraint).
     */
    public function changeStatusAdmin(
        Request $request,
        MaintenanceSystem $maintenanceSystem
    )
    {
        $oldStatus = $maintenanceSystem->status;

        $validated = $request->validate([
            'status' => ['required'],
            'delay_reason' => ['nullable', 'string'],
            'note' => ['nullable', 'string']
        ]);
        // Không kiểm tra workflow, admin được phép set sang bất kỳ trạng thái nào

        $data = [
            'status' => $validated['status'],
            'delay_reason' => $validated['delay_reason'] ?? null,
            'updated_by' => auth()->user()->email ?? null,
        ];

        $now = now();

        switch ($validated['status']) {
            case config('sla_status.code.WAITING_CONFIRM'):
                $completedAt = $now;
                $data['actual_completion_date'] = $completedAt;
                $data['delay_reason'] = '';

                $data['actual_duration'] = app(SlaCalculatorService::class)
                ->calculate(
                    $maintenanceSystem,
                    $completedAt
                );
                break;
            case 'COMPLETED':
                if (!$maintenanceSystem->completed_at) {
                    $data['completed_at'] = $now;
                    $data['completed_by'] = auth()->user()->email ?? null;
                }
                if ($maintenanceSystem->request_date && (isset($data['completed_at']) || $maintenanceSystem->completed_at)) {
                    $start = $maintenanceSystem->request_date;
                    $end = $data['completed_at'] ?? $maintenanceSystem->completed_at;
                    $actualDuration = ceil((strtotime($end) - strtotime($start)) / 60);
                    // $data['actual_duration'] = $actualDuration;
                }
                $data['delay_reason'] = '';
                break;
            case 'REOPEN':
                $data = array_merge($data, [
                    'acceptance_result' => null,
                    'acceptance_note' => null,
                    'acceptance_confirmed_by' => null,
                    'completed_at' => null,
                    'completed_by' => null,
                ]);
                break;
            default:
                break;
        }

        $maintenanceSystem->update($data);

        $maintenanceSystem->writeLog(
            id: $maintenanceSystem->id,
            action: 'CHANGE_STATUS_ADMIN',
            oldStatus: $oldStatus,
            newStatus: $maintenanceSystem->status,
            note: $validated['note'] ?? null
        );

        return response()->json([
            'success'    => true,
            'status' => $maintenanceSystem->status,
        ]);
    }

    public function acceptance(Request $request)
    {
        // dd($request->request);
        // abort_unless(auth()->user()->can('confirm maintenance'), 403);

        $request->validate([
            'id'     => 'required',
            'result' => 'required|in:accepted,rejected',
            'note'   => 'nullable|string|max:1000',
        ]);

        $item = MaintenanceSystem::findOrFail($request->id);

        if (!in_array($item->status, [
            config('sla_status.code_ht.COMPLETED'),
            config('sla_status.code_ht.LATED')
        ])) {
            return response()->json([
                'success' => false,
                'message' => 'Yêu cầu chưa đủ điều kiện nghiệm thu.'
            ], 422);
        }

        if ($request->result === 'rejected' && blank($request->note)) {
            return response()->json([
                'success' => false,
                'message' => 'Vui lòng nhập lý do không đạt.'
            ], 422);
        }

        DB::transaction(function () use ($request, $item) {

            $item->acceptance_result       = $request->result;
            $item->acceptance_note         = $request->note;
            $item->acceptance_confirmed_by = auth()->user()->name;
            $item->confirmed_at            = now();
            $item->is_confirmed            = ($request->result === 'accepted');

            $item->save();

            $item->writeLog(
                id: $item->id,
                action: 'ACCEPTANCE',
                oldStatus: $item->status,
                newStatus: $item->status,
                note: $request->note ?: ($request->result === 'accepted'
                                            ? 'Nghiệm thu đạt' : 'Nghiệm thu không đạt'),
            );
        });

        // refresh để lấy data mới
        $item->refresh();

        /*
        |--------------------------------------------------------------------------
        | 2. SEND MAIL → QUEUE (KHÔNG send sync)
        |--------------------------------------------------------------------------
        */
        try {
            Mail::to($item->technician_email)
                ->queue(new MaintenanceSystemAcceptanceMail($item));

        } catch (\Throwable $e) {
            \Log::error('Failed to queue acceptance email', [
                'id' => $item->id,
                'error' => $e->getMessage(),
            ]);
            \App\Services\LogService::error('queue',"Failed to queue system acceptance email", [
                    'time' => microtime(true),
                    'request_id' => $item->id,
                    'error' => $e->getMessage(),
                ]);
        }


        return response()->json([
            'success' => true
        ]);
    }

    public function bulkAcceptance(Request $request)
    {
        $user = auth()->user();

        if (
            ! $user
            || (
                ! $user->hasRole('admin')
                && ! $user->can('acceptance-system-task')
                && ! $user->can('confirm maintenance')
            )
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Bạn không có quyền nghiệm thu hàng loạt.',
            ], 403);
        }

        $validated = $request->validate([
            'month' => 'required|integer|min:1|max:12',
            'year'  => 'required|integer|min:2000|max:' . now()->year,
            'confirmed_at' => 'nullable|date',
        ]);

        $month = (int) $validated['month'];
        $year  = (int) $validated['year'];
        $start = Carbon::create($year, $month, 1)->startOfMonth();
        $nextMonthStart = $start->copy()->addMonth();
        $monthLabel = sprintf('%02d/%04d', $month, $year);
        $statuses = array_values(array_filter([
            config('sla_status.code_ht.COMPLETED', 'COMPLETED'),
            config('sla_status.code_ht.LATED', 'LATED'),
        ]));

        $eligibleQuery = function () use ($statuses, $start, $nextMonthStart) {
            return MaintenanceSystem::query()
                ->whereIn('status', $statuses)
                ->where(function ($query) {
                    $query->whereNull('is_confirmed')
                        ->orWhere('is_confirmed', 0)
                        ->orWhere('is_confirmed', false);
                })
                ->where(function ($query) {
                    $query->whereNull('acceptance_result')
                        ->orWhere('acceptance_result', '');
                })
                ->where(function ($query) use ($start, $nextMonthStart) {
                    $query->where(function ($completedAt) use ($start, $nextMonthStart) {
                        $completedAt->whereNotNull('completed_at')
                            ->where('completed_at', '>=', $start)
                            ->where('completed_at', '<', $nextMonthStart);
                    })->orWhere(function ($actualCompletion) use ($start, $nextMonthStart) {
                        $actualCompletion->where(function ($missingCompletedAt) {
                            $missingCompletedAt->whereNull('completed_at')
                                ->orWhere('completed_at', '');
                        })
                            ->whereNotNull('actual_completion_date')
                            ->where('actual_completion_date', '>=', $start)
                            ->where('actual_completion_date', '<', $nextMonthStart);
                    });
                });
        };

        $totalCandidates = $eligibleQuery()->count();

        if ($totalCandidates === 0) {
            return response()->json([
                'success' => true,
                'message' => "Không có bản ghi đủ điều kiện nghiệm thu trong tháng {$monthLabel}.",
                'data' => [
                    'found' => 0,
                    'accepted' => 0,
                    'emails_queued' => 0,
                    'emails_failed' => 0,
                    'without_email' => 0,
                ],
            ]);
        }

        $confirmedAt = ! empty($validated['confirmed_at'])
            ? Carbon::parse($validated['confirmed_at'], config('app.timezone'))
            : now();
        $confirmedBy = $user->name;
        $performedBy = $user->email ?? 'SYSTEM';
        $acceptedCount = 0;
        $emailQueuedCount = 0;
        $emailFailedCount = 0;
        $emailSkippedCount = 0;

        try {
            $eligibleQuery()
                ->orderBy('id')
                ->select([
                    'id',
                    'status',
                    'technician_email',
                    'branch_code',
                    'branch_email',
                ])
                ->chunkById(200, function ($items) use (
                    $monthLabel,
                    $confirmedAt,
                    $confirmedBy,
                    $performedBy,
                    &$acceptedCount,
                    &$emailQueuedCount,
                    &$emailFailedCount,
                    &$emailSkippedCount
                ) {
                    $ids = $items->modelKeys();

                    if ($ids === []) {
                        return;
                    }

                    $updatedIds = DB::transaction(function () use (
                        $ids,
                        $items,
                        $monthLabel,
                        $confirmedAt,
                        $confirmedBy,
                        $performedBy
                    ) {
                        $stillEligibleIds = MaintenanceSystem::query()
                            ->whereIn('id', $ids)
                            ->where(function ($query) {
                                $query->whereNull('is_confirmed')
                                    ->orWhere('is_confirmed', 0)
                                    ->orWhere('is_confirmed', false);
                            })
                            ->where(function ($query) {
                                $query->whereNull('acceptance_result')
                                    ->orWhere('acceptance_result', '');
                            })
                            ->lockForUpdate()
                            ->pluck('id');

                        if ($stillEligibleIds->isEmpty()) {
                            return collect();
                        }

                        MaintenanceSystem::query()
                            ->whereIn('id', $stillEligibleIds)
                            ->update([
                                'acceptance_result' => 'accepted',
                                'acceptance_note' => null,
                                'acceptance_confirmed_by' => $confirmedBy,
                                'confirmed_at' => $confirmedAt,
                                'is_confirmed' => true,
                                'updated_at' => $confirmedAt,
                            ]);

                            $logRows = $items
                            ->whereIn('id', $stillEligibleIds)
                            ->map(fn ($item) => [
                                'maintenance_system_id' => $item->id,
                                'action' => 'ACCEPTANCE',
                                'old_status' => $item->status,
                                'new_status' => $item->status,
                                'note' => "Nghiệm thu đạt tháng {$monthLabel}",
                                'performed_by' => $performedBy,
                                'created_at' => $confirmedAt,
                                'updated_at' => $confirmedAt,
                            ])
                            ->values()
                            ->all();

                        foreach (array_chunk($logRows, 200) as $logChunk) {
                            MaintenanceSystemLog::insert($logChunk);
                        }

                        return $stillEligibleIds;
                    });

                    foreach ($items->whereIn('id', $updatedIds) as $item) {
                        // Đồng bộ dữ liệu nghiệm thu cho email
                        $item->forceFill([
                            'acceptance_result' => 'accepted',
                            'acceptance_note' => null,
                            'acceptance_confirmed_by' => $confirmedBy,
                            'confirmed_at' => $confirmedAt,
                            'is_confirmed' => true,
                            'updated_at' => $confirmedAt,
                        ]);
                        if (blank($item->technician_email)) {
                            $emailSkippedCount++;
                            continue;
                        }

                        try {
                            Mail::to($item->technician_email)->queue(new MaintenanceSystemAcceptanceMail($item));
                            $emailQueuedCount++;
                        } catch (\Throwable $e) {
                            $emailFailedCount++;
                            \Log::error('Failed to queue bulk acceptance email', [
                                'id' => $item->id,
                                'error' => $e->getMessage(),
                            ]);
                        }
                    }

                    $acceptedCount += $updatedIds->count();
                });
        } catch (\Throwable $e) {
            \Log::error('Bulk maintenance system acceptance failed', [
                'month' => $month,
                'year' => $year,
                'accepted' => $acceptedCount,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => "Quá trình bị gián đoạn. Đã nghiệm thu {$acceptedCount} bản ghi trước khi xảy ra lỗi. Các bản ghi đã nghiệm thu sẽ được bỏ qua khi chạy lại.",
            ], 500);
        }

        return response()->json([
            'success' => true,
            'message' => "Đã nghiệm thu {$acceptedCount}/{$totalCandidates} bản ghi đủ điều kiện trong tháng {$monthLabel}.",
            'data' => [
                'month' => $month,
                'year' => $year,
                'found' => $totalCandidates,
                'accepted' => $acceptedCount,
                'emails_queued' => $emailQueuedCount,
                'emails_failed' => $emailFailedCount,
                'without_email' => $emailSkippedCount,
            ],
        ]);
    }

    public function destroy(MaintenanceSystem $maintenanceSystem)
    {
        $maintenanceSystem->delete();

        return back()->with(
            'success',
            'Đã xóa dữ liệu.'
        );
    }

    private function autoConfirm(MaintenanceSystem $maintenanceSystem): void
    {
        $maintenanceSystem->refresh();
        $slaService = app(SlaCalculatorService::class);
        $oldStatus = $maintenanceSystem->status;
        $newStatus = $slaService->determineSystemSlaStatus($maintenanceSystem);
        if ($maintenanceSystem->status === $newStatus) return;

        DB::transaction(function () use ($maintenanceSystem, $newStatus, $oldStatus) {
            $maintenanceSystem->update(['status' => $newStatus]);
           
            $maintenanceSystem->writeLog(
                id: $maintenanceSystem->id,
                action: 'CHANGE_STATUS',
                oldStatus: $oldStatus,
                newStatus: $newStatus,
                note: 'Auto duyệt yêu cầu'
            );
        });
    }

    /**
     * Cập nhật tên, email và số điện thoại của kỹ thuật viên cho MaintenanceSystem.
     *
     * @param Request $request
     * @param int $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function updateTechnicianInfo(Request $request, $id)
    {
        $item = MaintenanceSystem::find($id);

        if (!$item) {
            return response()->json([
                'success' => false,
                'message' => 'Không tìm thấy bản ghi.'
            ], 404);
        }

        $validated = $request->validate([
            'technician_name'   => 'required|string|max:255',
            'technician_email'  => 'required|email|max:255',
            'technician_mobile' => 'nullable|string|max:30',
        ]);

        $item->technician_name   = $validated['technician_name'];
        $item->technician_email  = $validated['technician_email'];
        $item->technician_mobile = $validated['technician_mobile'] ?? null;
        $item->save();

        return response()->json([
            'success' => true,
            'technician_name'   => $item->technician_name,
            'technician_email'  => $item->technician_email,
            'technician_mobile' => $item->technician_mobile,
        ]);
    }


    public function assignToMe($id)
    {
        $user = auth()->user();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Vui lòng đăng nhập.'
            ], 401);
        }

        // Chỉ kỹ thuật viên và admin được tự nhận công việc
        if (!$user->hasAnyRole(['technician_system', 'admin'])) {
            return response()->json([
                'success' => false,
                'message' => 'Bạn không có quyền nhận công việc.'
            ], 403);
        }

        if (blank($user->email) || blank($user->name)) {
            return response()->json([
                'success' => false,
                'message' => 'Tài khoản thiếu tên hoặc email.'
            ], 422);
        }

        try {
            DB::transaction(function () use ($id, $user) {

                $item = MaintenanceSystem::where('id', $id)
                    ->lockForUpdate()
                    ->firstOrFail();

                // Kiểm tra lại để tránh 2 người cùng nhận
                if (!blank($item->technician_email)) {
                    throw new \Illuminate\Http\Exceptions\HttpResponseException(
                        response()->json([
                            'success' => false,
                            'message' => 'Công việc đã được giao cho kỹ thuật viên khác.'
                        ], 409)
                    );
                }

                $item->technician_name = $user->name;
                $item->technician_email = $user->email;
                $item->updated_by = $user->email;
                $item->save();

                $item->writeLog(
                    id: $item->id,
                    action: 'ASSIGN_TO_ME',
                    oldStatus: $item->status,
                    newStatus: $item->status,
                    note: 'Tự nhận công việc: ' . $user->name . ' (' . $user->email . ')'
                );
            });

            return response()->json([
                'success' => true,
                'message' => 'Đã nhận công việc thành công.'
            ]);

        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            throw $e;
        } catch (\Throwable $e) {
            \Log::error('Assign maintenance system to self failed', [
                'id' => $id,
                'user' => $user->email,
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Có lỗi xảy ra khi nhận công việc.'
            ], 500);
        }
    }


    /**
     * Cập nhật trường actual_duration cho một MaintenanceSystem cụ thể.
     * Tính actual_duration dựa trên request_date và completed_at (hoặc ngày hiện tại nếu chưa có completed_at).
     *
     * @param int $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function updateActualDuration($id)
    {
        $item = MaintenanceSystem::find($id);

        if (!$item) {
            return response()->json([
                'success' => false,
                'message' => 'Không tìm thấy bản ghi.'
            ], 404);
        }

        // Kiểm tra các trường cần thiết
        if (!$item->request_date) {
            return response()->json([
                'success' => false,
                'message' => 'Thiếu trường request_date.'
            ], 400);
        }

        // Nếu chưa có actual_completion_date thì lấy ngày hiện tại
        $end = $item->actual_completion_date ?? now();

        // Sử dụng service đã có để tính actual_duration (giả sử là chuỗi 'HH:MM:SS')
        $slaService = app(SlaCalculatorService::class);
        $actualDuration = $slaService->calculateElapsedDuration($item->request_date, Carbon::parse($end));

        $item->actual_duration = $actualDuration;
        $item->save();

        return response()->json([
            'success' => true,
            'actual_duration' => $actualDuration
        ]);
    }

    public function setIncludeWeekendTrue($id)
    {
        $item = MaintenanceSystem::find($id);

        if (!$item) {
            return response()->json([
                'success' => false,
                'message' => 'Không tìm thấy bản ghi.'
            ], 404);
        }

        $item->include_saturday = true;
        $item->include_sunday = true;
        $item->save();

        return response()->json([
            'success' => true,
            'include_saturday' => $item->include_saturday,
            'include_sunday' => $item->include_sunday,
        ]);
    }

    public function getData()
    {
        // Lấy dữ liệu theo giá trị trong db của Store (model tại app/Models/Store.php)
        // Đưa về dạng phân chia theo area là 'north' hoặc 'south'
        $stores = \App\Models\Store::all()->toArray();

        $groupedStores = [
            'mien_bac' => [],
            'mien_nam' => [],
        ];

        foreach ($stores as $store) {
            $area = strtolower($store['area'] ?? '');
            if ($area === 'north') {
                $groupedStores['mien_bac'][] = $store;
            } elseif ($area === 'south') {
                $groupedStores['mien_nam'][] = $store;
            }
        }

        $data = $groupedStores;

        return $data;
    }

    public function getTechnicianData()
    {
        $data = config('technician_ht');
        return $data;
    }
    private function handleSendMail(
        MaintenanceSystem $maintenanceRequest,
        string $requestedStatus
    ): void {
    
        try {
    
            switch ($requestedStatus) {
    
                case config('sla_status.code_ht.WAITING_CONFIRM'):
    
                    Mail::to($maintenanceRequest->branch_email)
                        ->queue(new MaintenanceSystemCompletedMail($maintenanceRequest));
    
                    break;

                case config('sla_status.code_ht.PENDING'):
                    Mail::to($maintenanceRequest->technician_email)
                        ->queue(new MaintenanceSystemBuyerMail($maintenanceRequest));
                    break;
            }
    
        } catch (\Throwable $e) {
    
            // \Log::error('Send mail failed', [
            //     'maintenance_request_id' => $maintenanceRequest->id,
            //     'status' => $requestedStatus,
            //     'message' => $e->getMessage(),
            // ]);
            
            \App\Services\LogService::error('queue',"Failed to queue system send email", [
                    'time' => microtime(true),
                    'request_id' => $maintenanceRequest->id,
                    'status' => $requestedStatus,
                    'error' => $e->getMessage(),
                ]);
        }
    }
}
