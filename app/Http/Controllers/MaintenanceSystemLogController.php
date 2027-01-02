<?php

namespace App\Http\Controllers;

use App\Models\MaintenanceSystem;
use App\Models\MaintenanceSystemLog;
use Illuminate\Http\Request;

class MaintenanceSystemLogController extends Controller
{
    /**
     * Chỉ cho phép admin truy cập.
     */
    private function authorizeAdmin(): void
    {
        $user = auth()->user();

        $roles = $user
            ? $user->getRoleNames()
            : collect();

        abort_unless(
            $user && $roles->contains(
                fn ($role) => strtolower($role) === 'admin'
            ),
            403,
            'Bạn không có quyền truy cập chức năng này.'
        );
    }
    /**
     * Cập nhật nội dung log.
     */
    public function update(
        Request $request,
        $maintenance_system_id,
        $log_id
    ) {
        $this->authorizeAdmin();

        $maintenanceSystem = MaintenanceSystem::query()
            ->findOrFail($maintenance_system_id);

        // Không cho phép cập nhật log từ phiếu bảo trì khác.
        $log = MaintenanceSystemLog::query()
            ->where(
                'maintenance_system_id',
                $maintenanceSystem->id
            )
            ->findOrFail($log_id);

        $validated = $request->validate(
            [
                'action' => [
                    'required',
                    'string',
                    'max:50',
                ],
                'old_status' => [
                    'nullable',
                    'string',
                    'max:191',
                ],
                'new_status' => [
                    'nullable',
                    'string',
                    'max:191',
                ],
                'note' => [
                    'nullable',
                    'string',
                ],
                'performed_by' => [
                    'required',
                    'string',
                    'max:191',
                ],
            ],
            [
                'action.required' => 'Vui lòng nhập Action.',
                'action.max' => 'Action không được vượt quá 50 ký tự.',
                'old_status.max' => 'Old Status không được vượt quá 191 ký tự.',
                'new_status.max' => 'New Status không được vượt quá 191 ký tự.',
                'performed_by.required' => 'Vui lòng nhập người thực hiện.',
                'performed_by.max' => 'Người thực hiện không được vượt quá 191 ký tự.',
            ]
        );

        $log->fill($validated);
        $log->save();

        return redirect()->to(
            route('maintenance-system.show', $maintenanceSystem->id)
        )->with('success', 'Cập nhật lịch sử bảo trì thành công.');
    }

    /**
     * Xóa lịch sử thao tác.
     */
    public function destroy($maintenance_system_id, $log_id)
    {
        $this->authorizeAdmin();

        $maintenanceSystem = MaintenanceSystem::findOrFail(
            $maintenance_system_id
        );

        // Chỉ được xóa log thuộc đúng phiếu bảo trì.
        $log = MaintenanceSystemLog::query()
            ->where('maintenance_system_id', $maintenanceSystem->id)
            ->findOrFail($log_id);

        $log->delete();

        return redirect()->to(
            route('maintenance-system.show', $maintenanceSystem->id)
            . '?tab=history#history-tab-pane'
        )->with(
            'success',
            'Đã xóa bản ghi lịch sử #' . $log_id . ' thành công.'
        );
    }
}