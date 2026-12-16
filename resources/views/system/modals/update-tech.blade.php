@php
    $techList = collect(config('technician_ht', []));
@endphp
<div class="modal fade" id="updateTechModal" tabindex="-1" aria-labelledby="updateTechModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <form id="updateTechForm" method="POST" action="" autocomplete="off">
            @csrf
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="updateTechModalLabel">Cập nhật kỹ thuật viên</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Đóng"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label for="technician_name" class="form-label">Tên kỹ thuật viên <span class="text-danger">*</span></label>
                        <select class="form-select" id="technician_name" name="technician_name" required>
                            <option value="">-- Chọn kỹ thuật viên --</option>
                            @foreach($techList as $tech)
                                <option 
                                    value="{{ $tech['name'] }}"
                                    data-email="{{ $tech['email'] ?? '' }}"
                                    data-mobile="{{ $tech['mobile'] ?? '' }}"
                                >{{ $tech['name'] }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="mb-3">
                        <label for="technician_mail" class="form-label">Email kỹ thuật viên <span class="text-danger">*</span></label>
                        <input type="email" class="form-control" id="technician_mail" name="technician_mail" maxlength="255" required>
                    </div>
                    <div class="mb-3">
                        <label for="technician_mobile" class="form-label">Số điện thoại</label>
                        <input type="text" class="form-control" id="technician_mobile" name="technician_mobile" maxlength="30">
                    </div>
                    <div class="alert alert-danger d-none" id="updateTechError"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Huỷ</button>
                    <button type="submit" class="btn btn-primary">Cập nhật</button>
                </div>
            </div>
        </form>
    </div>
</div>
<!-- JS đã xử lý trong resources/js/maintenance.js (xem từ dòng 1576) -->
<script>
document.addEventListener('DOMContentLoaded', function () {
    const technicianNameSelect = document.getElementById('technician_name');
    const technicianEmailInput = document.getElementById('technician_mail');
    const technicianMobileInput = document.getElementById('technician_mobile');

    if (technicianNameSelect) {
        technicianNameSelect.addEventListener('change', function () {
            const selectedOption = this.options[this.selectedIndex];

            if (!selectedOption || !selectedOption.value) {
                technicianEmailInput.value = '';
                technicianMobileInput.value = '';
                return;
            }

            const email = selectedOption.dataset.email || '';
            const mobile = selectedOption.dataset.mobile || '';

            technicianEmailInput.value = email.trim();
            technicianMobileInput.value = mobile.trim();

            // Kích hoạt sự kiện input/change nếu có code khác theo dõi
            technicianEmailInput.dispatchEvent(new Event('input', { bubbles: true }));
            technicianEmailInput.dispatchEvent(new Event('change', { bubbles: true }));
        });
    }
});
</script>