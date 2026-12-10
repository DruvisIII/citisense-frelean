import 'package:flutter_test/flutter_test.dart';

import 'package:citisense/api_client.dart';
import 'package:citisense/my_reports.dart';

void main() {
  test('Report time from the API is shown in Philippine time', () {
    // Saved by a UTC database (Railway) at 13:50 UTC = 9:50 PM in Manila.
    expect(shortReportDateTime('2026-11-29T13:50:59+00:00'),
        contains('Nov 29'));
    expect(shortReportDateTime('2026-11-29T13:50:59+00:00'),
        contains('9:50 PM'));

    // The same moment from a database running on Philippine time (XAMPP).
    expect(shortReportDateTime('2026-11-29T21:50:59+08:00'),
        contains('9:50 PM'));

    // Just after midnight in Manila is still the next day there.
    expect(shortReportDateTime('2026-11-29T16:05:00+00:00'),
        contains('Nov 30'));
    expect(shortReportDateTime('2026-11-29T16:05:00+00:00'),
        contains('12:05 AM'));
  });

  test('toManilaTime is UTC+8 whatever the phone time zone is', () {
    final manila = toManilaTime(DateTime.utc(2026, 11, 29, 13, 50));
    expect([manila.year, manila.month, manila.day, manila.hour, manila.minute],
        [2026, 11, 29, 21, 50]);
  });

  test('Missing report time', () {
    expect(shortReportDateTime(null), 'Date unavailable');
    expect(shortReportDateTime(''), 'Date unavailable');
  });
}
