import 'package:flutter_test/flutter_test.dart';

import 'package:citisense/report_categories.dart';

void main() {
  test('Every category has its own ID; Others is last', () {
    final ids = reportCategories.map((c) => c.fallbackId).toSet();
    expect(ids.length, reportCategories.length);
    expect(reportCategories.last.name, 'Others');
  });

  test('IDs sent for each category (before the server list is loaded)', () {
    expect(ReportCategoryIds.idFor('Waste Accumulation'), 'CATE001');
    expect(ReportCategoryIds.idFor('Road Potholes'), 'CATE003');
    expect(ReportCategoryIds.idFor('Blocked Drainage'), 'CATE002');
    expect(ReportCategoryIds.idFor('Noise Disturbance'), 'CATE008');
    expect(ReportCategoryIds.idFor('Others'), 'CATE004');
    expect(ReportCategoryIds.idFor('Something else'), 'CATE004');
  });

  test('Only the categories the AI was trained on can be AI suggestions', () {
    final ai = reportCategories
        .where((c) => c.aiDetectable)
        .map((c) => c.name)
        .toList();
    expect(ai, ['Waste Accumulation', 'Road Potholes']);
  });
}
