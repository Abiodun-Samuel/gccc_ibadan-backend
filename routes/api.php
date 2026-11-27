<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ClientErrorLogController;
use App\Http\Controllers\FirstTimerController;
use App\Http\Controllers\FollowupFeedbackController;
use App\Http\Controllers\FollowUpStatusController;
use App\Http\Controllers\FormController;
use App\Http\Controllers\MailController;
use App\Http\Controllers\MediaController;
use App\Http\Controllers\MemberController;
use App\Http\Controllers\MessageController;
use App\Http\Controllers\ServiceController;
use App\Http\Controllers\UnitController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\UsherAttendanceController;
use App\Enums\RoleEnum;
use App\Http\Controllers\EventController;
use App\Http\Controllers\HangoutAttendanceController;
use App\Http\Controllers\HangoutController;
use App\Http\Controllers\HangoutGameController;
use App\Http\Controllers\HangoutMatController;
use App\Http\Controllers\HangoutPaintballController;
use App\Http\Controllers\HangoutRegistrationController;
use App\Http\Controllers\HangoutSettingsController;
use App\Http\Controllers\RedeemableItemController;
use App\Http\Controllers\RegistrationController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/

// ============================================================================
// PUBLIC ROUTES (No Authentication Required)
// ============================================================================

Route::prefix('auth')->name('auth.')->group(function () {
    Route::post('/login', [AuthController::class, 'login'])->name('login');
    Route::post('/register', [AuthController::class, 'register'])->name('register');
    Route::post('/forgot-password', [AuthController::class, 'sendResetLink'])->name('forgot-password');
    Route::post('/reset-password', [AuthController::class, 'reset'])->name('reset-password');
});

Route::middleware('guest')->group(function () {

    Route::prefix('event-registrations')->group(function () {
        Route::get('/', [RegistrationController::class, 'index']);
        Route::post('/', [RegistrationController::class, 'store']);
    });

    Route::prefix('events')->group(function () {
        Route::get('/', [EventController::class, 'index']);
        Route::get('/closest',  [EventController::class, 'closest']);
        Route::get('/{event:slug}', [EventController::class, 'show']);
    });

    // GCCC Hangout (separate from events)
    Route::prefix('hangout')->name('hangout.')->group(function () {
        Route::get('/', [HangoutController::class, 'show'])->name('show');
        Route::post('/registrations', [HangoutController::class, 'register'])
            ->middleware('throttle:20,1')
            ->name('register');
        Route::post('/registrations/lookup', [HangoutController::class, 'lookup'])
            ->middleware('throttle:10,1')
            ->name('lookup');
        // A member's feedback, once the hangout has started.
        Route::post('/feedback', [HangoutController::class, 'feedback'])
            ->middleware('throttle:10,1')
            ->name('feedback');
    });

    // Guest First Timer Registration
    Route::post('/first-timers', [FirstTimerController::class, 'store'])
        ->middleware('throttle:30,1')
        ->name('first-timers.guest.store');

    Route::get('/services', [ServiceController::class, 'index'])->name('services.index');
    // Client Error Logging
    Route::post('/client-errors', [ClientErrorLogController::class, 'store'])->name('client-errors.store');
    // Media
    Route::get('/media', [MediaController::class, 'index'])->name('media.index');
});

// ============================================================================
// AUTHENTICATED ROUTES (Require Authentication)
// ============================================================================

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/award/points', [UserController::class, 'award']);
    Route::post('/', [RegistrationController::class, 'store']);
    // Guest Form Submission
    Route::post('/forms', [FormController::class, 'store'])->name('forms.guest.store');
    // Public Services
    Route::prefix('redeemable-items')->group(function () {
        Route::get('/',                          [RedeemableItemController::class, 'index']);
        Route::post('/{redeemableItem}/redeem',  [RedeemableItemController::class, 'redeem']);
    });
    // ------------------------------------------------------------------------
    // Authentication & User Profile
    // ------------------------------------------------------------------------
    Route::prefix('auth')->name('auth.')->group(function () {
        Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
        Route::get('/me', [AuthController::class, 'me'])->name('me');
    });

    Route::prefix('profile')->name('profile.')->group(function () {
        Route::put('/update', [UserController::class, 'update'])->name('update');
    });

    // Alternative route for backward compatibility
    Route::put('/update-profile', [UserController::class, 'update'])->name('user.update-profile');

    // ------------------------------------------------------------------------
    // Services
    // ------------------------------------------------------------------------
    Route::prefix('services')->name('services.')->group(function () {
        Route::get('/today-service', [ServiceController::class, 'today'])->name('today');
        Route::get('/core-app-data', [ServiceController::class, 'fetchCoreAppData'])->name('core-app-data');
    });

    // ------------------------------------------------------------------------
    // Follow-Up System
    // ------------------------------------------------------------------------
    Route::prefix('follow-up-statuses')->name('follow-up-statuses.')->group(function () {
        Route::get('/', [FollowUpStatusController::class, 'index'])->name('index');
        Route::post('/', [FollowUpStatusController::class, 'store'])->name('store');
        Route::get('/{followUpStatus}', [FollowUpStatusController::class, 'show'])->name('show');
        Route::put('/{followUpStatus}', [FollowUpStatusController::class, 'update'])->name('update');
        Route::patch('/{followUpStatus}', [FollowUpStatusController::class, 'update'])->name('patch');
        Route::delete('/{followUpStatus}', [FollowUpStatusController::class, 'destroy'])->name('destroy');
    });

    Route::prefix('followup-feedbacks')->name('followup-feedbacks.')->group(function () {
        Route::get('/', [FollowupFeedbackController::class, 'index'])->name('index');
        Route::post('/', [FollowupFeedbackController::class, 'store'])->name('store');
        Route::get('/{followupFeedback}', [FollowupFeedbackController::class, 'show'])->name('show');
        Route::put('/{followupFeedback}', [FollowupFeedbackController::class, 'update'])->name('update');
        Route::patch('/{followupFeedback}', [FollowupFeedbackController::class, 'update'])->name('patch');
        Route::delete('/{followupFeedback}', [FollowupFeedbackController::class, 'destroy'])->name('destroy');
    });

    // Follow-up Feedback Reports
    Route::prefix('followup-reports')->name('followup-reports.')->group(function () {
        Route::get('/first-timers', [FollowupFeedbackController::class, 'getFirstTimersWithFollowups'])->name('first-timers');
        Route::get('/absent-members', [FollowupFeedbackController::class, 'getAbsentMembersWithFollowups'])->name('absent-members');
        Route::get('/all-members', [FollowupFeedbackController::class, 'getMembersWithFollowups'])->name('all-members');
    });

    // Backward compatibility routes for followup feedbacks
    Route::get('/first-timers/followup-feedbacks', [FollowupFeedbackController::class, 'getFirstTimersWithFollowups']);
    Route::get('/absent-members/followup-feedbacks', [FollowupFeedbackController::class, 'getAbsentMembersWithFollowups']);
    Route::get('/all-members/followup-feedbacks', [FollowupFeedbackController::class, 'getMembersWithFollowups']);
    Route::get('/members/{user}/followup-feedbacks', [FollowupFeedbackController::class, 'getFollowUpsByMember']);
    Route::get('/first-timers/{firstTimer}/followup-feedbacks', [FollowupFeedbackController::class, 'getFollowUpsByFirstTimer']);

    // ------------------------------------------------------------------------
    // First Timers Management
    // ------------------------------------------------------------------------
    Route::prefix('first-timers')->name('first-timers.')->group(function () {
        Route::get('/', [FirstTimerController::class, 'index'])->name('index');
        Route::get('/report', [FirstTimerController::class, 'getFirstTimerReport'])->name('report');
        Route::get('/assigned', [FirstTimerController::class, 'getAssignedFirstTimers'])->name('assigned');
        // Admins and the Follow Up Unit add a first timer from the table (only the needed details).
        Route::post('/quick', [FirstTimerController::class, 'quickStore'])->name('quick-store');
        Route::get('/{firstTimer}', [FirstTimerController::class, 'show'])->name('show');
        Route::put('/{firstTimer}', [FirstTimerController::class, 'update'])->name('update');
        Route::post('/{firstTimer}/welcome-email', [FirstTimerController::class, 'sendFirstTimerWelcomeEmail'])->name('welcome-email');
    });

    // ------------------------------------------------------------------------
    // Members Management
    // ------------------------------------------------------------------------
    Route::prefix('members')->name('members.')->group(function () {
        Route::get('/', [MemberController::class, 'index'])->name('index');
        Route::post('/', [MemberController::class, 'store'])->name('store');
        Route::get('/users/all', [MemberController::class, 'getAllUsers'])->name('users.all');
        Route::get('/{member}', [MemberController::class, 'show'])->name('show');
        Route::put('/{member}', [MemberController::class, 'update'])->name('update');
        Route::patch('/{member}', [MemberController::class, 'update'])->name('patch');
        // Deleting accounts is for admins only.
        Route::delete('/{member}', [MemberController::class, 'destroy'])
            ->middleware('role:' . RoleEnum::ADMIN->value)
            ->name('destroy-single');
        Route::post('/delete', [MemberController::class, 'destroy'])
            ->middleware('role:' . RoleEnum::ADMIN->value)
            ->name('destroy');
    });

    // ------------------------------------------------------------------------
    // Attendance (User)
    // ------------------------------------------------------------------------
    Route::prefix('attendance')->name('attendance.')->group(function () {
        Route::post('/mark', [AttendanceController::class, 'markAttendance'])->name('mark');
        Route::get('/history', [AttendanceController::class, 'history'])->name('history');
        Route::get('/monthly-stats', [AttendanceController::class, 'getUserAttendanceMonthlyStats'])->name('monthly-stats');
        Route::get('/report', [AttendanceController::class, 'getAttendanceReport'])->name('report');
    });

    // ------------------------------------------------------------------------
    // Usher Attendance
    // ------------------------------------------------------------------------
    Route::prefix('usher-attendance')->name('usher-attendance.')->group(function () {
        Route::get('/', [UsherAttendanceController::class, 'index'])->name('index');
        Route::post('/', [UsherAttendanceController::class, 'store'])->name('store');
        Route::get('/{usherAttendance}', [UsherAttendanceController::class, 'show'])->name('show');
        Route::put('/{usherAttendance}', [UsherAttendanceController::class, 'update'])->name('update');
        Route::patch('/{usherAttendance}', [UsherAttendanceController::class, 'update'])->name('patch');
        Route::delete('/{usherAttendance}', [UsherAttendanceController::class, 'destroy'])->name('destroy');
    });


    // ------------------------------------------------------------------------
    // Messaging System
    // ------------------------------------------------------------------------
    Route::prefix('messages')->name('messages.')->group(function () {
        // Get messages
        Route::get('/inbox', [MessageController::class, 'inbox'])->name('inbox');
        Route::get('/sent', [MessageController::class, 'sent'])->name('sent');
        Route::get('/archived', [MessageController::class, 'archived'])->name('archived');
        Route::get('/unread-count', [MessageController::class, 'unreadCount'])->name('unread-count');

        // Conversations
        Route::get('/conversations', [MessageController::class, 'recentConversations'])->name('conversations');
        Route::get('/conversation/{userId}', [MessageController::class, 'conversation'])->name('conversation');

        // CRUD operations
        Route::post('/', [MessageController::class, 'store'])->name('store');
        Route::get('/{messageId}', [MessageController::class, 'show'])->name('show');
        Route::delete('/{message}', [MessageController::class, 'destroy'])->name('destroy');

        // Reply to message
        Route::post('/{message}/reply', [MessageController::class, 'reply'])->name('reply');

        // Mark as read/unread
        Route::patch('/{message}/mark-read', [MessageController::class, 'markAsRead'])->name('mark-read');
        Route::patch('/{message}/mark-unread', [MessageController::class, 'markAsUnread'])->name('mark-unread');
        Route::post('/mark-multiple-read', [MessageController::class, 'markMultipleAsRead'])->name('mark-multiple-read');

        // Archive/Unarchive
        Route::patch('/{message}/archive', [MessageController::class, 'archive'])->name('archive');
        Route::patch('/{message}/unarchive', [MessageController::class, 'unarchive'])->name('unarchive');

        // Bulk operations
        Route::post('/bulk-delete', [MessageController::class, 'bulkDelete'])->name('bulk-delete');

        // Search
        Route::get('/search/query', [MessageController::class, 'search'])->name('search');
    });

    // ========================================================================
    // LEADER ROUTES (Admin & Leader Access)
    // ========================================================================
    Route::prefix('leaders')
        ->name('leaders.')
        ->middleware(['role:' . RoleEnum::ADMIN->value . '|' . RoleEnum::LEADER->value])
        ->group(function () {
            // Units Management
            Route::prefix('units')->name('units.')->group(function () {
                Route::get('/', [UnitController::class, 'index'])->name('index');
                Route::post('/', [UnitController::class, 'store'])->name('store');
                Route::get('/{unit}', [UnitController::class, 'show'])->name('show');
                Route::put('/{unit}', [UnitController::class, 'update'])->name('update');
                Route::patch('/{unit}', [UnitController::class, 'update'])->name('patch');
                Route::delete('/{unit}', [UnitController::class, 'destroy'])->name('destroy');
            });

            // Leader-specific User Routes
            Route::get('/absentees', [UserController::class, 'getAssignedAbsentees'])->name('absentees');
            Route::get('/assigned-members', [UserController::class, 'getAssignedMembers'])->name('assigned-members');
        });

    // Backward compatibility for leader routes
    Route::get('/leaders/absentees', [UserController::class, 'getAssignedAbsentees']);
    Route::get('/members/assigned', [UserController::class, 'getAssignedMembers']);

    // ========================================================================
    // ADMIN ROUTES (Admin-Only Access)
    // ========================================================================
    Route::prefix('admin')
        ->name('admin.')
        ->middleware(['role:' . RoleEnum::ADMIN->value])
        ->group(function () {

            Route::prefix('redeemable-items')->group(function () {
                Route::get('/',                          [RedeemableItemController::class, 'adminIndex']);
                Route::post('/',                         [RedeemableItemController::class, 'store']);
                Route::put('/{redeemableItem}',          [RedeemableItemController::class, 'update']);
                Route::patch('/{redeemableItem}',        [RedeemableItemController::class, 'update']);
                Route::delete('/{redeemableItem}',       [RedeemableItemController::class, 'destroy']);
            });

            Route::prefix('event-registrations')->group(function () {
                Route::put('/{registration}', [RegistrationController::class, 'update']);
                Route::delete('/{registration}', [RegistrationController::class, 'destroy']);
            });

            Route::prefix('hangout')->name('hangout.')->group(function () {
                // Registration switches: new registrations on/off, adding children on update on/off.
                Route::get('/settings', [HangoutSettingsController::class, 'show'])->name('settings.show');
                Route::patch('/settings', [HangoutSettingsController::class, 'update'])->name('settings.update');

                Route::get('/registrations', [HangoutRegistrationController::class, 'index'])->name('registrations.index');
                Route::get('/registrations/export', [HangoutRegistrationController::class, 'export'])->name('registrations.export');
                // The CSV: every field, starting name, email and mat (for a mail merge).
                Route::get('/registrations/export/csv', [HangoutRegistrationController::class, 'exportCsv'])->name('registrations.export.csv');
                // Delete one registration (the children on it go too), or just one child.
                Route::delete('/registrations/{id}', [HangoutRegistrationController::class, 'destroy'])
                    ->whereNumber('id')
                    ->name('registrations.destroy');
                Route::delete('/registrations/{registration}/children/{child}', [HangoutRegistrationController::class, 'destroyChild'])
                    ->whereNumber(['registration', 'child'])
                    ->name('registrations.children.destroy');

                // On the day: mark an adult (optionally with their children) or one child present,
                // and save what an adult said about the hangout.
                Route::patch('/registrations/{id}/attendance', [HangoutAttendanceController::class, 'registration'])
                    ->whereNumber('id')
                    ->name('registrations.attendance');
                Route::patch('/registrations/{registration}/children/{child}/attendance', [HangoutAttendanceController::class, 'child'])
                    ->whereNumber(['registration', 'child'])
                    ->name('registrations.children.attendance');
                Route::patch('/registrations/{id}/feedback', [HangoutAttendanceController::class, 'feedback'])
                    ->whereNumber('id')
                    ->name('registrations.feedback');

                // On the day: each game's players and each meal's people (adults and children),
                // ticked off as they play or collect it; and changing someone's game or meal.
                Route::prefix('games')->name('games.')->group(function () {
                    Route::get('/players', [HangoutGameController::class, 'players'])->name('players.index');
                    Route::patch('/players/{kind}/{id}', [HangoutGameController::class, 'played'])
                        ->whereIn('kind', ['adult', 'child'])
                        ->whereNumber('id')
                        ->name('players.played');
                });
                Route::prefix('meals')->name('meals.')->group(function () {
                    Route::get('/people', [HangoutGameController::class, 'diners'])->name('people.index');
                    Route::patch('/people/{kind}/{id}', [HangoutGameController::class, 'served'])
                        ->whereIn('kind', ['adult', 'child'])
                        ->whereNumber('id')
                        ->name('people.served');
                });
                Route::patch('/people/{kind}/{id}', [HangoutGameController::class, 'change'])
                    ->whereIn('kind', ['adult', 'child'])
                    ->whereNumber('id')
                    ->name('people.change');

                // A pledge came in (or not).
                Route::patch('/registrations/{id}/support', [HangoutAttendanceController::class, 'support'])
                    ->whereNumber('id')
                    ->name('registrations.support');

                // Paintball groups: move players, add, rename, remove or rearrange groups.
                Route::prefix('paintball')->name('paintball.')->group(function () {
                    Route::post('/groups', [HangoutPaintballController::class, 'store'])->name('groups.store');
                    Route::post('/groups/rearrange', [HangoutPaintballController::class, 'rearrange'])->name('groups.rearrange');
                    Route::patch('/groups/{group}', [HangoutPaintballController::class, 'update'])->name('groups.update');
                    Route::delete('/groups/{group}', [HangoutPaintballController::class, 'destroy'])->name('groups.destroy');
                    Route::patch('/players/{kind}/{id}', [HangoutPaintballController::class, 'move'])
                        ->whereIn('kind', ['adult', 'child'])
                        ->whereNumber('id')
                        ->name('players.move');
                });

                // Mats: who sits where; move someone, or regroup everyone.
                Route::prefix('mats')->name('mats.')->group(function () {
                    Route::get('/', [HangoutMatController::class, 'index'])->name('index');
                    Route::post('/regroup', [HangoutMatController::class, 'regroup'])->name('regroup');
                    Route::patch('/people/{kind}/{id}', [HangoutMatController::class, 'move'])
                        ->whereIn('kind', ['adult', 'child'])
                        ->whereNumber('id')
                        ->name('people.move');
                });
            });

            // --------------------------------------------------------------------
            // Admin Dashboard & Analytics
            // --------------------------------------------------------------------
            Route::get('/analytics', [AdminController::class, 'getAdminAnalytics'])->name('analytics');

            // --------------------------------------------------------------------
            // Admin User Management
            // --------------------------------------------------------------------
            Route::prefix('users')->name('users.')->group(function () {
                Route::post('/assign-role', [AdminController::class, 'assignRoleToUsers'])->name('assign-role');
                Route::post('/sync-permissions', [AdminController::class, 'syncUsersPermissions'])->name('sync-permissions');
            });

            // Backward compatibility
            Route::post('/assign-role', [AdminController::class, 'assignRoleToUsers']);
            Route::post('/sync-permissions', [AdminController::class, 'syncUsersPermissions']);

            // --------------------------------------------------------------------
            // Admin First Timers
            // --------------------------------------------------------------------
            Route::prefix('first-timers')->name('first-timers.')->group(function () {
                Route::get('/analytics', [FirstTimerController::class, 'getFirstTimersAnalytics'])->name('analytics');
                Route::post('/integrated/assign-member-role', [FirstTimerController::class, 'assignMemberRole'])->name('assign-member-role');
                // Permanently delete several first timers (people who are now members are skipped).
                Route::post('/delete', [FirstTimerController::class, 'destroyMany'])->name('delete');
            });

            // --------------------------------------------------------------------
            // Admin Members
            // --------------------------------------------------------------------
            Route::prefix('members')->name('members.')->group(function () {
                Route::get('/role/{role}', [MemberController::class, 'getMembersByRole'])->name('by-role');
                Route::post('/assign', [MemberController::class, 'assignMembers'])->name('assign');
                Route::post('/glory-team/update', [MemberController::class, 'updateGloryTeamMembers'])->name('glory-team.update');
            });

            // --------------------------------------------------------------------
            // Admin Forms
            // --------------------------------------------------------------------
            Route::prefix('forms')->name('forms.')->group(function () {
                Route::get('/', [FormController::class, 'index'])->name('index');
                Route::delete('/', [FormController::class, 'destroy'])->name('destroy');
                Route::patch('/completed', [FormController::class, 'markAsCompleted'])->name('mark-completed');
            });

            // --------------------------------------------------------------------
            // Admin Attendance
            // --------------------------------------------------------------------
            Route::prefix('attendance')->name('attendance.')->group(function () {
                Route::get('/', [AttendanceController::class, 'index'])->name('index');
                Route::post('/mark', [AttendanceController::class, 'adminMarkAttendance'])->name('mark');
                Route::post('/mark-absentees', [AttendanceController::class, 'markAbsentees'])->name('mark-absentees');
                Route::post('/assign-absentees-to-leaders', [AttendanceController::class, 'assignAbsenteesToLeaders'])->name('assign-absentees');
                Route::post('/badges/award', [AttendanceController::class, 'awardMonthlyBadges'])->name('badges.award');
                Route::get('/monthly-stats', [AttendanceController::class, 'getAdminAttendanceMonthlyStats'])->name('monthly-stats');
            });

            // --------------------------------------------------------------------
            // Admin Media
            // --------------------------------------------------------------------
            Route::prefix('media')->name('media.')->group(function () {
                Route::post('/fetch', [MediaController::class, 'fetchFromYouTube'])->name('fetch-youtube');
            });

            // --------------------------------------------------------------------
            // Events
            // --------------------------------------------------------------------
            Route::prefix('events')->group(function () {
                Route::post('/', [EventController::class, 'store']);
                Route::put('/{event}', [EventController::class, 'update']);
                Route::patch('/{event}', [EventController::class, 'update']);
                Route::delete('/{event}', [EventController::class, 'destroy']);
            });

            // --------------------------------------------------------------------
            // Admin Mail
            // --------------------------------------------------------------------
            Route::prefix('mail')->name('mail.')->group(function () {
                Route::post('/bulk', [MailController::class, 'sendBulkMail'])->name('bulk');
            });
        });
});
