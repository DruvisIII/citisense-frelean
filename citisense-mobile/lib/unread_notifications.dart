import 'package:flutter/foundation.dart';

// ============================================================
// UNREAD NOTIFICATIONS (bottom navigation badge)
// ------------------------------------------------------------
// The number of unread notifications of the logged-in user, taken from
// the server's list (get_notifications.php, which only returns the user's
// own notifications). The Notifications page sets it every time it loads
// that list (on open, push, app resume and every few seconds through
// LiveUpdates) and whenever it marks something read.
//
// It is never a separate running tally, so the same notification arriving
// through both a push and the in-app list is still counted once.
// ============================================================

class UnreadNotifications {
  UnreadNotifications._();

  static final ValueNotifier<int> count = ValueNotifier<int>(0);

  /// Counts the unread items of a full notification list.
  static void updateFrom(Iterable<Map<String, dynamic>> notifications) {
    count.value = notifications.where((item) => item['isRead'] != true).length;
  }

  /// On log out: the next user starts from their own count.
  static void clear() => count.value = 0;
}
