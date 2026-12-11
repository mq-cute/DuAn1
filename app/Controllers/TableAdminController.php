<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Csrf;
use App\Core\Database;
use App\Models\Booking;
use App\Models\Table;
use DomainException;
use Throwable;

final class TableAdminController extends Controller
{
    public function details(string $id): void
    {
        $currentUser = $this->requireRole('admin');
        $tableId = filter_var($id, FILTER_VALIDATE_INT);
        $model = new Table(Database::connection());
        $table = $tableId === false || $tableId < 1 ? null : $model->findById((int) $tableId);
        if ($table === null) {
            $this->render('admin/tables/details', [
                'pageTitle' => 'Không tìm thấy bàn — Foodify Admin',
                'currentUser' => $currentUser,
                'table' => null,
                'bookingHistory' => [],
            ], 404, 'layouts/admin');
            return;
        }

        $this->render('admin/tables/details', [
            'pageTitle' => 'Chi tiết bàn ' . (string) ($table['code'] ?? '') . ' — Foodify Admin',
            'currentUser' => $currentUser,
            'table' => $table,
        ], 200, 'layouts/admin');
    }

    public function detailsJson(string $id): void
    {
        $this->requireRole('admin');
        $tableId = filter_var($id, FILTER_VALIDATE_INT);
        $details = $tableId === false || $tableId < 1
            ? null
            : (new Table(Database::connection()))->adminDetails((int)$tableId);

        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, private');
        if ($details === null) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Không tìm thấy bàn.'], JSON_UNESCAPED_UNICODE);
            return;
        }

        echo json_encode(['success' => true, 'data' => $details], JSON_UNESCAPED_UNICODE);
    }

    public function index(): void
    {
        $currentUser = $this->requireRole('admin');
        $db = Database::connection();
        $tableModel = new Table($db);

        // Kích hoạt giải phóng các bàn đặt trước mà khách đến muộn
        (new Booking($db))->autoReleaseLateBookings();

        $selectedAreaId = isset($_GET['area_id']) && is_numeric($_GET['area_id']) ? (int) $_GET['area_id'] : null;
        $floorData = $tableModel->getFloorPlanData($selectedAreaId);
        $allTables = $tableModel->allWithAreas();
        $rooms = $tableModel->allRooms();

        $this->render('admin/tables/index', [
            'pageTitle' => 'Sơ đồ Bàn ăn & Quản lý Không gian — Foodify Admin',
            'currentUser' => $currentUser,
            'areas' => $floorData['areas'],
            'tablesByArea' => $floorData['tablesByArea'],
            'totalTables' => $floorData['totalTables'],
            'counts' => $floorData['counts'],
            'allTables' => $allTables,
            'rooms' => $rooms,
            'selectedAreaId' => $selectedAreaId,
            'csrfToken' => Csrf::token(),
            'message' => is_string($_GET['message'] ?? null) ? $_GET['message'] : '',
        ], 200, 'layouts/admin');
    }

    public function createArea(): void
    {
        $this->requireRole('admin');
        if (!$this->verifyCsrf()) {
            $this->redirect('/admin/tables?message=invalid_csrf');
        }

        $name = trim((string)($_POST['name'] ?? ''));
        if ($name === '') {
            $this->redirect('/admin/tables?message=area_name_required');
        }

        $db = Database::connection();
        $tableModel = new Table($db);
        $tableModel->createArea([
            'name' => $name,
            'description' => trim((string)($_POST['description'] ?? '')),
            'sort_order' => (int)($_POST['sort_order'] ?? 0),
        ]);

        $this->redirect('/admin/tables?message=area_created');
    }

    public function updateArea(string $id): void
    {
        $this->requireRole('admin');
        if (!$this->verifyCsrf()) {
            $this->redirect('/admin/tables?message=invalid_csrf');
        }

        $name = trim((string)($_POST['name'] ?? ''));
        if ($name === '') {
            $this->redirect('/admin/tables?message=area_name_required');
        }

        $db = Database::connection();
        $tableModel = new Table($db);
        $tableModel->updateArea((int)$id, [
            'name' => $name,
            'description' => trim((string)($_POST['description'] ?? '')),
            'sort_order' => (int)($_POST['sort_order'] ?? 0),
        ]);

        $this->redirect('/admin/tables?message=area_updated');
    }

    public function deleteArea(string $id): void
    {
        $this->requireRole('admin');
        if (!$this->verifyCsrf()) {
            $this->redirect('/admin/tables?message=invalid_csrf');
        }

        $db = Database::connection();
        $tableModel = new Table($db);
        $success = $tableModel->deleteArea((int)$id);

        if (!$success) {
            $this->redirect('/admin/tables?message=area_has_tables');
        }

        $this->redirect('/admin/tables?message=area_deleted');
    }

    public function createRoom(): void
    {
        $this->requireRole('admin');
        if (!$this->verifyCsrf()) {
            $this->redirect('/admin/tables?message=invalid_csrf');
        }

        $name = trim((string)($_POST['name'] ?? ''));
        $code = strtoupper(trim((string)($_POST['code'] ?? '')));
        $roomTypeId = (int)($_POST['room_type_id'] ?? 0);
        $roomType = ($_POST['room_type'] ?? 'standard') === 'vip' ? 'vip' : 'standard';
        $bookingFeeInput = array_key_exists('booking_fee', $_POST)
            ? filter_var($_POST['booking_fee'], FILTER_VALIDATE_FLOAT)
            : null;
        if ($name === '' || $code === '' || $roomTypeId <= 0 || $bookingFeeInput === false || ($bookingFeeInput !== null && $bookingFeeInput < 0)) {
            $this->redirect('/admin/tables?message=room_info_required');
        }

        try {
            (new Table(Database::connection()))->createRoom([
                'room_type_id' => $roomTypeId,
                'code' => $code,
                'name' => $name,
                'description' => trim((string)($_POST['description'] ?? '')),
                'room_type' => $roomType,
                'booking_fee' => $bookingFeeInput ?? 250000,
                'is_active' => !empty($_POST['is_active']),
                'sort_order' => (int)($_POST['sort_order'] ?? 0),
            ]);
            $this->redirect('/admin/tables?message=room_created');
        } catch (\PDOException) {
            $this->redirect('/admin/tables?message=room_code_exists');
        }
    }

    public function updateRoom(string $id): void
    {
        $this->requireRole('admin');
        if (!$this->verifyCsrf()) {
            $this->redirect('/admin/tables?message=invalid_csrf');
        }

        $name = trim((string)($_POST['name'] ?? ''));
        $code = strtoupper(trim((string)($_POST['code'] ?? '')));
        $roomTypeId = (int)($_POST['room_type_id'] ?? 0);
        $roomType = ($_POST['room_type'] ?? 'standard') === 'vip' ? 'vip' : 'standard';
        $bookingFeeInput = array_key_exists('booking_fee', $_POST)
            ? filter_var($_POST['booking_fee'], FILTER_VALIDATE_FLOAT)
            : null;
        if ($name === '' || $code === '' || $roomTypeId <= 0 || $bookingFeeInput === false || ($bookingFeeInput !== null && $bookingFeeInput < 0)) {
            $this->redirect('/admin/tables?message=room_info_required');
        }

        try {
            (new Table(Database::connection()))->updateRoom((int)$id, [
                'room_type_id' => $roomTypeId,
                'code' => $code,
                'name' => $name,
                'description' => trim((string)($_POST['description'] ?? '')),
                'room_type' => $roomType,
                'booking_fee' => $bookingFeeInput,
                'is_active' => !empty($_POST['is_active']),
                'sort_order' => (int)($_POST['sort_order'] ?? 0),
            ]);
            $this->redirect('/admin/tables?message=room_updated');
        } catch (\PDOException) {
            $this->redirect('/admin/tables?message=room_code_exists');
        }
    }

    public function createTable(): void
    {
        $this->requireRole('admin');
        if (!$this->verifyCsrf()) {
            $this->redirect('/admin/tables?message=invalid_csrf');
        }

        $code = strtoupper(trim((string)($_POST['code'] ?? '')));
        $name = trim((string)($_POST['name'] ?? ''));
        $areaId = (int)($_POST['area_id'] ?? 0);
        $roomId = (int)($_POST['room_id'] ?? 0);
        $capacity = max(1, (int)($_POST['capacity'] ?? 4));

        if ($code === '' || $name === '' || $areaId <= 0 || $roomId <= 0) {
            $this->redirect('/admin/tables?message=table_info_required');
        }

        $db = Database::connection();
        $tableModel = new Table($db);

        // Kiểm tra mã bàn trùng
        if ($tableModel->findByCode($code) !== null) {
            $this->redirect('/admin/tables?message=table_code_exists');
        }

        $tableModel->createTable([
            'area_id' => $areaId,
            'room_id' => $roomId,
            'code' => $code,
            'name' => $name,
            'capacity' => $capacity,
            'status' => (string)($_POST['status'] ?? 'empty'),
            'is_active' => !isset($_POST['is_active']) || $_POST['is_active'] === '1',
            'position_x' => (int)($_POST['position_x'] ?? 50),
            'position_y' => (int)($_POST['position_y'] ?? 50),
            'is_vip' => !empty($_POST['is_vip']) ? 1 : 0,
            'vip_privileges' => trim((string)($_POST['vip_privileges'] ?? '')),
            'description' => trim((string)($_POST['description'] ?? '')),
        ]);

        $this->redirect('/admin/tables?message=table_created');
    }

    public function updateTable(string $id): void
    {
        $this->requireRole('admin');
        if (!$this->verifyCsrf()) {
            $this->redirect('/admin/tables?message=invalid_csrf');
        }

        $tableId = (int)$id;
        $code = strtoupper(trim((string)($_POST['code'] ?? '')));
        $name = trim((string)($_POST['name'] ?? ''));
        $areaId = (int)($_POST['area_id'] ?? 0);
        $roomId = (int)($_POST['room_id'] ?? 0);
        $capacity = max(1, (int)($_POST['capacity'] ?? 4));

        if ($code === '' || $name === '' || $areaId <= 0 || $roomId <= 0) {
            $this->redirect('/admin/tables?message=table_info_required');
        }

        $db = Database::connection();
        $tableModel = new Table($db);

        if ($tableModel->findById($tableId) === null) {
            $this->redirect('/admin/tables?message=update_failed');
        }

        // Kiểm tra mã bàn trùng với bàn khác
        $existing = $tableModel->findByCode($code);
        if ($existing !== null && (int)$existing['id'] !== $tableId) {
            $this->redirect('/admin/tables?message=table_code_exists');
        }

        $tableModel->updateTable($tableId, [
            'area_id' => $areaId,
            'room_id' => $roomId,
            'code' => $code,
            'name' => $name,
            'capacity' => $capacity,
            'status' => (string)($_POST['status'] ?? 'empty'),
            'position_x' => (int)($_POST['position_x'] ?? 50),
            'position_y' => (int)($_POST['position_y'] ?? 50),
            'is_vip' => !empty($_POST['is_vip']) ? 1 : 0,
            'vip_privileges' => trim((string)($_POST['vip_privileges'] ?? '')),
            'description' => trim((string)($_POST['description'] ?? '')),
        ]);

        $this->redirect('/admin/tables?message=table_updated');
    }

    public function deleteTable(string $id): void
    {
        $this->requireRole('admin');
        if (!$this->verifyCsrf()) {
            $this->redirect('/admin/tables?message=invalid_csrf');
        }

        $tableId = (int)$id;
        $db = Database::connection();
        $tableModel = new Table($db);
        $success = $tableModel->deleteTable($tableId);

        if (!$success) {
            $this->redirect('/admin/tables?message=table_in_use');
        }

        $this->redirect('/admin/tables?message=table_deleted');
    }

    public function savePositions(): void
    {
        $this->requireRole('admin');
        
        $input = file_get_contents('php://input');
        $data = json_decode($input, true);

        if (!is_array($data) || !isset($data['positions']) || !is_array($data['positions'])) {
            header('Content-Type: application/json');
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Invalid data format']);
            exit;
        }

        $db = Database::connection();
        $tableModel = new Table($db);
        $tableModel->updatePositions($data['positions']);

        header('Content-Type: application/json');
        echo json_encode(['success' => true, 'message' => 'Lưu vị trí sơ đồ thành công']);
        exit;
    }

    public function updateStatus(string $id): void
    {
        $user = $this->requireRole('admin');
        if (!$this->verifyCsrf()) {
            $this->redirect('/admin/tables?message=invalid_csrf');
        }

        $tableId = (int)$id;
        $newStatus = (string)($_POST['status'] ?? '');
        if (!in_array($newStatus, ['empty', 'cleaning', 'locked', 'in_use'], true)) {
            $this->redirect('/admin/tables?message=update_failed');
        }

        $db = Database::connection();
        $tableModel = new Table($db);
        $details = $tableModel->adminDetails($tableId);
        if ($details === null) {
            $this->redirect('/admin/tables?message=update_failed');
        }

        if (($details['table']['status'] ?? null) === 'cleaning' && $newStatus !== 'empty') {
            $this->redirect('/admin/tables?message=update_failed');
        }

        if ($newStatus === 'in_use') {
            $booking = $details['booking'];
            if ($booking === null || !in_array($booking['status'], ['pending', 'confirmed', 'waiting_pending', 'seated'], true)) {
                $this->redirect('/admin/tables?message=checkin_required');
            }
            try {
                $result = (new Booking($db))->checkinAndOpenTable((int)$booking['id'], (int)$user['id']);
                $this->redirect('/staff/pos?table_id=' . $result['table_id'] . '&order_id=' . $result['order_id'] . '&message=booking_seated');
            } catch (DomainException) {
                $this->redirect('/admin/tables?message=update_failed');
            }
        }

        if ($newStatus === 'empty' && ($details['table']['status'] ?? null) === 'cleaning') {
            $success = $tableModel->completeCleaning($tableId);
            $this->redirect('/admin/tables?message=' . ($success ? 'status_updated' : 'update_failed'));
        }

        if (in_array($newStatus, ['empty', 'cleaning', 'locked'], true)
            && ($details['booking'] !== null || $details['order'] !== null)) {
            $this->redirect('/admin/tables?message=table_has_active_booking_or_order');
        }

        $success = $tableModel->updateStatus($tableId, $newStatus);

        $this->redirect('/admin/tables?message=' . ($success ? 'status_updated' : 'update_failed'));
    }

    public function updateVip(string $id): void
    {
        $this->requireRole('admin');
        if (!$this->verifyCsrf()) {
            $this->redirect('/admin/tables?message=invalid_csrf');
        }

        $tableId = (int)$id;
        $isVip = !empty($_POST['is_vip']) ? 1 : 0;
        $vipPrivileges = trim((string)($_POST['vip_privileges'] ?? ''));
        $desc = trim((string)($_POST['description'] ?? ''));

        $db = Database::connection();
        $stmt = $db->prepare("UPDATE restaurant_tables SET is_vip = :is_vip, vip_privileges = :priv, description = :desc, updated_at = NOW() WHERE id = :id");
        $stmt->execute([
            'is_vip' => $isVip,
            'priv' => $vipPrivileges,
            'desc' => $desc,
            'id' => $tableId,
        ]);

        $this->redirect('/admin/tables?message=vip_updated');
    }
}
