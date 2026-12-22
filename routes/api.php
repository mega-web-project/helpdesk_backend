<?php

use App\Http\Controllers\Api\V1\AdministrationController;
use App\Http\Controllers\Api\V1\AdminUserController;
use App\Http\Controllers\Api\V1\AnnouncementController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\ChatController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\DeviceIssuanceImportController;
use App\Http\Controllers\Api\V1\EmployeeRecordController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\OperationsController;
use App\Http\Controllers\Api\V1\ProjectBudgetController;
use App\Http\Controllers\Api\V1\ProjectController;
use App\Http\Controllers\Api\V1\ProjectReportController;
use App\Http\Controllers\Api\V1\RefDataController;
use App\Http\Controllers\Api\V1\TicketController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.v1.')->group(function (): void {
    Route::get('/departments', [RefDataController::class, 'publicDepartments']);
    Route::post('/chat', [ChatController::class, 'respond']);

    Route::post('/auth/register', [AuthController::class, 'register']);
    Route::post('/auth/login', [AuthController::class, 'login']);
    Route::post('/auth/forgot-password', [AuthController::class, 'forgotPassword']);
    Route::post('/auth/resend-verification', [AuthController::class, 'resendVerification']);
    Route::post('/auth/reset-password', [AuthController::class, 'resetPassword']);
    Route::get('/auth/email/verify/{id}/{hash}', [AuthController::class, 'verifyEmail'])
        ->name('auth.email.verify')
        ->middleware('signed');

    Route::middleware('api.token')->group(function (): void {
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::patch('/auth/me', [AuthController::class, 'updateMe']);
        Route::post('/auth/me/avatar', [AuthController::class, 'uploadMyAvatar']);
        Route::get('/auth/me/avatar', [AuthController::class, 'myAvatar']);
        Route::delete('/auth/me/avatar', [AuthController::class, 'deleteMyAvatar']);
        Route::post('/auth/email/verification-notification', [AuthController::class, 'sendVerificationNotification']);

        Route::get('/ref-data', [RefDataController::class, 'index']);
        Route::get('/dashboard', [DashboardController::class, 'index']);

        Route::get('/categories', [CategoryController::class, 'index']);
        Route::post('/categories', [CategoryController::class, 'store']);
        Route::patch('/categories/{category}', [CategoryController::class, 'update']);
        Route::delete('/categories/{category}', [CategoryController::class, 'destroy']);

        Route::get('/tickets', [TicketController::class, 'index']);
        Route::post('/tickets', [TicketController::class, 'store']);
        Route::get('/tickets/{ticket}', [TicketController::class, 'show']);
        Route::patch('/tickets/{ticket}', [TicketController::class, 'update']);
        Route::post('/tickets/{ticket}/messages', [TicketController::class, 'addMessage']);
        Route::post('/tickets/{ticket}/attachments', [TicketController::class, 'addAttachments']);
        Route::get('/attachments/{attachment}/download', [TicketController::class, 'downloadAttachment']);
        Route::post('/tickets/{ticket}/rate', [TicketController::class, 'rate']);

        Route::get('/announcements', [AnnouncementController::class, 'index']);
        Route::post('/announcements', [AnnouncementController::class, 'store']);
        Route::patch('/announcements/{announcement}', [AnnouncementController::class, 'update']);
        Route::delete('/announcements/{announcement}', [AnnouncementController::class, 'destroy']);

        Route::get('/notifications', [NotificationController::class, 'index']);
        Route::post('/notifications/fcm-token', [NotificationController::class, 'storeFcmToken']);
        Route::delete('/notifications/fcm-token', [NotificationController::class, 'deleteFcmToken']);
        Route::post('/notifications/test-push', [NotificationController::class, 'sendTestPush']);
        Route::patch('/notifications/{notification}/read', [NotificationController::class, 'markRead']);
        Route::patch('/notifications/read-all', [NotificationController::class, 'markAllRead']);

        Route::get('/admin/users', [AdminUserController::class, 'index']);
        Route::post('/admin/users', [AdminUserController::class, 'store']);
        Route::patch('/admin/users/{user}/role', [AdminUserController::class, 'updateRole']);
        Route::patch('/admin/users/{user}', [AdminUserController::class, 'update']);
        Route::delete('/admin/users/{user}', [AdminUserController::class, 'destroy']);
        Route::get('/admin/technicians', [AdminUserController::class, 'technicians']);
        Route::get('/admin/employees', [EmployeeRecordController::class, 'index']);
        Route::post('/admin/employees', [EmployeeRecordController::class, 'store']);
        Route::post('/admin/employees/bulk', [EmployeeRecordController::class, 'bulkStore']);
        Route::patch('/admin/employees/{employee}', [EmployeeRecordController::class, 'update']);
        Route::delete('/admin/employees/{employee}', [EmployeeRecordController::class, 'destroy']);

        Route::get('/teams', [AdministrationController::class, 'teams']);
        Route::post('/teams', [AdministrationController::class, 'saveTeam']);
        Route::patch('/teams/{team}', [AdministrationController::class, 'saveTeam']);
        Route::delete('/teams/{team}', [AdministrationController::class, 'deleteTeam']);
        Route::post('/departments', [AdministrationController::class, 'saveDepartment']);
        Route::patch('/departments/{department}', [AdministrationController::class, 'saveDepartment']);
        Route::delete('/departments/{department}', [AdministrationController::class, 'deleteDepartment']);
        Route::patch('/sla/{priority}', [AdministrationController::class, 'saveSla']);
        Route::get('/audit-events', [AdministrationController::class, 'audit']);
        Route::get('/reports', [AdministrationController::class, 'report']);

        Route::get('/assets', [OperationsController::class, 'assets']);
        Route::post('/assets', [OperationsController::class, 'saveAsset']);
        Route::patch('/assets/{asset}', [OperationsController::class, 'saveAsset']);
        Route::delete('/assets/{asset}', [OperationsController::class, 'deleteAsset']);
        Route::get('/device-assignments', [OperationsController::class, 'assignments']);
        Route::post('/device-assignments/import', [DeviceIssuanceImportController::class, 'import']);
        Route::post('/device-assignments', [OperationsController::class, 'saveAssignment']);
        Route::patch('/device-assignments/{assignment}', [OperationsController::class, 'saveAssignment']);
        Route::delete('/device-assignments/{assignment}', [OperationsController::class, 'deleteAssignment']);
        Route::post('/device-assignments/{assignment}/sign', [OperationsController::class, 'signAssignment']);
        Route::get('/device-assignments/{assignment}/signature', [OperationsController::class, 'assignmentSignature']);
        Route::post('/device-assignments/{assignment}/return', [OperationsController::class, 'returnAssignment']);

        Route::get('/vault-items', [OperationsController::class, 'vaultItems']);
        Route::post('/vault-items', [OperationsController::class, 'saveVaultItem']);
        Route::patch('/vault-items/{vaultItem}', [OperationsController::class, 'saveVaultItem']);
        Route::post('/vault-items/{vaultItem}/reveal', [OperationsController::class, 'revealVaultItem']);
        Route::delete('/vault-items/{vaultItem}', [OperationsController::class, 'deleteVaultItem']);
        Route::get('/inventory', [OperationsController::class, 'inventory']);
        Route::post('/inventory/items', [OperationsController::class, 'saveInventoryItem']);
        Route::patch('/inventory/items/{inventoryItem}', [OperationsController::class, 'saveInventoryItem']);
        Route::post('/inventory/items/{inventoryItem}/adjust', [OperationsController::class, 'adjustInventoryItem']);
        Route::delete('/inventory/items/{inventoryItem}', [OperationsController::class, 'deleteInventoryItem']);
        Route::post('/inventory/categories', [OperationsController::class, 'saveInventoryCategory']);
        Route::patch('/inventory/categories/{inventoryCategory}', [OperationsController::class, 'saveInventoryCategory']);
        Route::delete('/inventory/categories/{inventoryCategory}', [OperationsController::class, 'deleteInventoryCategory']);

        Route::get('/subscriptions/invoices/download', [OperationsController::class, 'downloadInvoice']);
        Route::post('/subscriptions/invoices', [OperationsController::class, 'uploadInvoice']);
        Route::post('/subscriptions/reminders', [OperationsController::class, 'subscriptionReminders']);
        Route::get('/subscriptions', [OperationsController::class, 'subscriptions']);
        Route::post('/subscriptions', [OperationsController::class, 'saveSubscription']);
        Route::patch('/subscriptions/{subscription}', [OperationsController::class, 'saveSubscription']);
        Route::delete('/subscriptions/{subscription}', [OperationsController::class, 'deleteSubscription']);

        Route::get('/projects/stats', [ProjectController::class, 'stats']);
        Route::get('/projects', [ProjectController::class, 'index']);
        Route::post('/projects', [ProjectController::class, 'save']);
        Route::get('/projects/{project}', [ProjectController::class, 'show']);
        Route::patch('/projects/{project}', [ProjectController::class, 'save']);
        Route::delete('/projects/{project}', [ProjectController::class, 'destroy']);
        Route::post('/projects/{project}/tasks', [ProjectController::class, 'saveTask']);
        Route::patch('/projects/{project}/tasks/{task}', [ProjectController::class, 'saveTask']);
        Route::patch('/project-tasks/{task}/move', [ProjectController::class, 'moveTask']);
        Route::delete('/project-tasks/{task}', [ProjectController::class, 'deleteTask']);
        Route::post('/projects/{project}/milestones', [ProjectController::class, 'saveMilestone']);
        Route::patch('/projects/{project}/milestones/{milestone}', [ProjectController::class, 'saveMilestone']);
        Route::delete('/project-milestones/{milestone}', [ProjectController::class, 'deleteMilestone']);
        Route::post('/project-tasks/{task}/checklist', [ProjectController::class, 'saveChecklistItem']);
        Route::patch('/project-tasks/{task}/checklist/{item}', [ProjectController::class, 'saveChecklistItem']);
        Route::delete('/project-checklist/{item}', [ProjectController::class, 'deleteChecklistItem']);
        Route::post('/projects/{project}/comments', [ProjectController::class, 'addComment']);
        Route::post('/projects/{project}/comments/read', [ProjectController::class, 'markCommentsRead']);
        Route::delete('/project-comments/{comment}', [ProjectController::class, 'deleteComment']);
        Route::post('/projects/{project}/time-entries', [ProjectController::class, 'logTime']);
        Route::delete('/project-time-entries/{entry}', [ProjectController::class, 'deleteTimeEntry']);
        Route::post('/projects/{project}/files', [ProjectController::class, 'uploadFile']);
        Route::get('/project-files/{file}/download', [ProjectController::class, 'downloadFile']);
        Route::delete('/project-files/{file}', [ProjectController::class, 'deleteFile']);
        Route::post('/projects/{project}/snapshot', [ProjectController::class, 'snapshot']);

        Route::get('/project-reports', [ProjectReportController::class, 'index']);
        Route::get('/project-budgets', [ProjectBudgetController::class, 'index']);
        Route::get('/projects/{project}/budget', [ProjectBudgetController::class, 'show']);
        Route::patch('/projects/{project}/budget', [ProjectBudgetController::class, 'updateBudget']);
        Route::post('/projects/{project}/budget-lines', [ProjectBudgetController::class, 'saveLine']);
        Route::patch('/projects/{project}/budget-lines/{line}', [ProjectBudgetController::class, 'saveLine']);
        Route::delete('/project-budget-lines/{line}', [ProjectBudgetController::class, 'deleteLine']);
        Route::post('/projects/{project}/expenses', [ProjectBudgetController::class, 'saveExpense']);
        Route::patch('/projects/{project}/expenses/{expense}', [ProjectBudgetController::class, 'saveExpense']);
        Route::delete('/project-expenses/{expense}', [ProjectBudgetController::class, 'deleteExpense']);
    });
});
