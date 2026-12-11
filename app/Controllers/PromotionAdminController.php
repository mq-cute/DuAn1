<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Csrf;
use App\Core\Database;
use App\Models\Voucher;
use Throwable;

final class PromotionAdminController extends Controller
{
    public function vouchers(): void
    {
        $currentUser = $this->requireRole('admin');
        $db = Database::connection();
        $voucherModel = new Voucher($db);

        $vouchers = $voucherModel->allActive();

        $this->render('admin/promotions/index', [
            'pageTitle' => 'Quản Lý Voucher — Foodify Admin',
            'currentUser' => $currentUser,
            'vouchers' => $vouchers,
            'csrfToken' => Csrf::token(),
            'message' => is_string($_GET['message'] ?? null) ? $_GET['message'] : '',
            'error' => is_string($_GET['error'] ?? null) ? $_GET['error'] : '',
        ], 200, 'layouts/admin');
    }

    public function createVoucher(): void
    {
        $this->requireRole('admin');
        if (!$this->verifyCsrf()) {
            $this->redirect('/admin/vouchers?error=invalid_csrf');
        }

        $code = strtoupper(trim((string)($_POST['code'] ?? '')));
        $title = trim((string)($_POST['title'] ?? ''));
        $description = trim((string)($_POST['description'] ?? ''));
        $discountType = (string)($_POST['discount_type'] ?? 'percentage');
        $discountValue = (float)($_POST['discount_value'] ?? 0);
        $minOrderAmount = (float)($_POST['min_order_amount'] ?? 0);
        $startDate = (string)($_POST['start_date'] ?? date('Y-m-d H:i:s'));
        $endDate = (string)($_POST['end_date'] ?? date('Y-m-d H:i:s', strtotime('+30 days')));

        if ($code === '' || $title === '' || $discountValue <= 0) {
            $this->redirect('/admin/vouchers?error=invalid_data');
        }

        $db = Database::connection();
        $stmt = $db->prepare(
            "INSERT INTO vouchers (code, title, description, discount_type, discount_value, min_order_amount, start_date, end_date, is_active, created_at, updated_at)
             VALUES (:code, :title, :desc, :type, :val, :min_ord, :sdate, :edate, 1, NOW(), NOW())"
        );
        try {
            $stmt->execute([
                'code' => $code,
                'title' => $title,
                'desc' => $description,
                'type' => $discountType,
                'val' => $discountValue,
                'min_ord' => $minOrderAmount,
                'sdate' => $startDate,
                'edate' => $endDate,
            ]);
            $this->redirect('/admin/vouchers?message=voucher_created');
        } catch (Throwable) {
            $this->redirect('/admin/vouchers?error=code_exists');
        }
    }

}
