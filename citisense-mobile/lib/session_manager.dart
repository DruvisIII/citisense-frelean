import 'dart:async';
import 'dart:convert';

import 'package:firebase_messaging/firebase_messaging.dart';
import 'package:flutter/material.dart';
import 'package:http/http.dart' as http;

import 'package:citisense/api_config.dart';
import 'package:citisense/app_theme.dart';
import 'package:citisense/auth_session.dart';
import 'package:citisense/home.dart';
import 'package:citisense/landing.dart';
import 'package:citisense/live_updates.dart';
import 'package:citisense/login.dart';
import 'package:citisense/notification_router.dart';
import 'package:citisense/unread_notifications.dart';

/// Lets code outside widgets (push notifications, expired sessions)
/// navigate.
final GlobalKey<NavigatorState> appNavigatorKey = GlobalKey<NavigatorState>();

/// Result of checking the saved session when the app opens.
enum RestoreResult { loggedIn, loggedOut, banned }

// ============================================================
// SESSION MANAGER
// ------------------------------------------------------------
// - restore(): when the app opens, reuse the saved session.
// - openHome(): Home becomes the only page, so the back button
//   never returns to Log In.
// - logout(): only from the Log Out button.
// - sessionExpired(): the server no longer accepts the token.
// ============================================================

class SessionManager {
  SessionManager._();

  static bool _handlingExpiry = false;

  /// Checks the saved session with the server.
  ///
  /// Without internet the saved session is still used (the user stays
  /// logged in); only a definite "expired" answer logs the user out.
  static Future<RestoreResult> restore() async {
    final found = await AuthSession.load();
    if (!found) return RestoreResult.loggedOut;

    try {
      final response = await http
          .post(
            Uri.parse('$apiBaseUrl/session.php'),
            headers: AuthSession.headers(),
            body: {'action': 'restore'},
          )
          .timeout(const Duration(seconds: 10));

      Map<String, dynamic> body = const {};
      try {
        final decoded = jsonDecode(response.body);
        if (decoded is Map<String, dynamic>) body = decoded;
      } on FormatException {
        body = const {};
      }

      if (response.statusCode == 403 && body['code'] == 'ACCOUNT_BANNED') {
        // Banned while the app was closed: the start page shows why.
        await AuthSession.clear();
        final reason = body['banReason']?.toString().trim() ?? '';
        lastBanReason = reason.isEmpty ? null : reason;
        return RestoreResult.banned;
      }

      if (response.statusCode == 401 || body['code'] == 'SESSION_EXPIRED') {
        await AuthSession.clear();
        return RestoreResult.loggedOut;
      }

      if (response.statusCode == 200 && body['success'] == true) {
        final user = body['user'];
        if (user is Map) {
          await AuthSession.updateUser(
            SessionUser.fromJson(Map<String, dynamic>.from(user)),
          );
        }
      }
    } catch (e) {
      // Offline or the server is slow: keep the saved session.
      debugPrint('[SESSION] Restore check skipped: $e');
    }

    final user = AuthSession.user;
    if (user == null || !user.hasBarangay) {
      await AuthSession.clear();
      return RestoreResult.loggedOut;
    }
    return RestoreResult.loggedIn;
  }

  /// The Home page for the saved account.
  static Widget homeFor(SessionUser user) => HomePage(
    userID: user.userID,
    firstName: user.firstName,
    lastName: user.lastName,
    email: user.email,
    contactNo: user.contactNo,
    profilePic: user.profilePic,
    barangayID: user.barangayID,
  );

  /// Opens Home and removes every page under it (Landing, Log In, ...).
  static void openHome(BuildContext context, SessionUser user) {
    Navigator.of(context).pushAndRemoveUntil(
      MaterialPageRoute<void>(builder: (_) => homeFor(user)),
      (route) => false,
    );
  }

  /// Logs out on the server and on this phone, then shows Log In with
  /// nothing behind it, so Back cannot reopen the app's pages.
  static Future<void> logout() async {
    final token = AuthSession.token;

    LiveUpdates.instance.stop();
    UnreadNotifications.clear();
    NotificationRouter.detach();

    if (token != null) {
      String? fcmToken;
      try {
        fcmToken = await FirebaseMessaging.instance.getToken().timeout(
          const Duration(seconds: 3),
        );
      } catch (_) {
        fcmToken = null;
      }

      try {
        await http
            .post(
              Uri.parse('$apiBaseUrl/session.php'),
              headers: AuthSession.headers(),
              body: {
                'action': 'logout',
                if (fcmToken != null && fcmToken.isNotEmpty)
                  'fcmToken': fcmToken,
              },
            )
            .timeout(const Duration(seconds: 8));
      } catch (e) {
        // The phone forgets the session anyway; the server ends it
        // after 30 days without use.
        debugPrint('[SESSION] Server logout failed: $e');
      }
    }

    await AuthSession.clear();
    _showLogin();
  }

  /// Forgets this phone's session (live updates, badge, pending push,
  /// saved token). Shared by session expiry and bans.
  static Future<void> _endLocalSession() async {
    LiveUpdates.instance.stop();
    UnreadNotifications.clear();
    NotificationRouter.detach();
    await AuthSession.clear();
  }

  /// The barangay's reason for the latest ban seen at start-up, if any.
  static String? lastBanReason;
  static bool _handlingBan = false;

  /// The server says the barangay banned this account (while logged in,
  /// at start-up or at login): the session ends at once, then the notice
  /// with the admin's reason; OK opens the landing page.
  static Future<void> accountBanned(String? reason) async {
    if (_handlingBan) return;
    _handlingBan = true;
    try {
      await _endLocalSession();
      await showBanNotice(reason);
    } finally {
      _handlingBan = false;
    }
  }

  /// "Account banned" message with an OK button that opens the landing
  /// page (nothing behind it, so Back cannot return to the app's pages).
  static Future<void> showBanNotice(String? reason) async {
    final context = appNavigatorKey.currentContext;
    if (context == null || !context.mounted) {
      _showLanding();
      return;
    }
    await showDialog<void>(
      context: context,
      barrierDismissible: false,
      builder: (dialogContext) => PopScope(
        canPop: false,
        // Looks like a restriction, not an ordinary error: block icon, red
        // heading, the admin's reason in its own box, centred OK.
        child: AlertDialog(
          icon: Container(
            width: 64,
            height: 64,
            decoration: const BoxDecoration(
              color: AppColors.dangerSoft,
              shape: BoxShape.circle,
            ),
            child: const Icon(
              Icons.block_rounded,
              size: 36,
              color: AppColors.danger,
            ),
          ),
          title: const Text(
            'Account Banned',
            textAlign: TextAlign.center,
            style: TextStyle(
              fontFamily: appHeadingFontFamily,
              fontSize: 20,
              fontWeight: FontWeight.w800,
              color: AppColors.danger,
            ),
          ),
          content: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              const Text(
                'Your CitiSense account has been banned by the barangay. '
                'Please contact your barangay office.',
                textAlign: TextAlign.center,
                style: TextStyle(
                  fontFamily: appFontFamily,
                  fontSize: 14.5,
                  height: 1.45,
                  color: AppColors.textSecondary,
                ),
              ),
              if (reason != null && reason.isNotEmpty) ...[
                const SizedBox(height: 16),
                Container(
                  padding: const EdgeInsets.all(14),
                  decoration: BoxDecoration(
                    color: AppColors.dangerSoft,
                    borderRadius: BorderRadius.circular(AppRadius.md),
                    border: Border.all(
                      color: AppColors.danger.withValues(alpha: 0.25),
                    ),
                  ),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      const Text(
                        'REASON FROM YOUR BARANGAY',
                        style: TextStyle(
                          fontFamily: appHeadingFontFamily,
                          fontSize: 11.5,
                          fontWeight: FontWeight.w800,
                          letterSpacing: 0.6,
                          color: AppColors.danger,
                        ),
                      ),
                      const SizedBox(height: 6),
                      Text(
                        reason,
                        style: const TextStyle(
                          fontFamily: appFontFamily,
                          fontSize: 14.5,
                          height: 1.45,
                          fontWeight: FontWeight.w600,
                          color: AppColors.ink,
                        ),
                      ),
                    ],
                  ),
                ),
              ],
            ],
          ),
          actionsAlignment: MainAxisAlignment.center,
          actions: [
            SizedBox(
              width: 140,
              child: ElevatedButton(
                onPressed: () => Navigator.of(dialogContext).pop(),
                child: const Text('OK'),
              ),
            ),
          ],
        ),
      ),
    );
    _showLanding();
  }

  static void _showLanding() {
    final navigator = appNavigatorKey.currentState;
    if (navigator == null) return;
    navigator.pushAndRemoveUntil(
      MaterialPageRoute<void>(builder: (_) => loggedOutHome),
      (route) => false,
    );
  }

  /// Called when the server rejects the token (expired or revoked).
  static Future<void> sessionExpired() async {
    if (_handlingExpiry || _handlingBan || !AuthSession.isLoggedIn) return;
    _handlingExpiry = true;
    try {
      await _endLocalSession();
      _showLogin();

      final context = appNavigatorKey.currentContext;
      if (context != null && context.mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(
            content: Text(
              'Your session has expired. Please log in again. If your '
              'password was changed on another phone, use the new one.',
            ),
          ),
        );
      }
    } finally {
      _handlingExpiry = false;
    }
  }

  static void _showLogin() {
    final navigator = appNavigatorKey.currentState;
    if (navigator == null) return;

    navigator.pushAndRemoveUntil(
      MaterialPageRoute<void>(builder: (_) => const LoginPage()),
      (route) => false,
    );
  }

  /// First page when nobody is logged in.
  static Widget get loggedOutHome => const LandingPage();
}
