import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:http/http.dart' as http;

import 'package:citisense/api_config.dart';
import 'package:citisense/auth_session.dart';

/// One type of issue a resident can report.
class ReportCategory {
  const ReportCategory(
    this.name,
    this.fallbackId,
    this.icon, {
    this.aiDetectable = false,
  });

  /// Name shown in the app.
  final String name;

  /// categoryID used when the server's list could not be loaded.
  final String fallbackId;

  final IconData icon;

  /// True only for categories the photo AI was trained on (the Roboflow
  /// model knows "waste accumulation" and "pothole"). The other
  /// categories are always chosen by the resident.
  final bool aiDetectable;
}

/// Categories offered in the report form, in this order. "Others" stays
/// last. The same rows are added to the database by the API
/// (rewards_core.php), so names and IDs match.
const List<ReportCategory> reportCategories = [
  ReportCategory(
    'Waste Accumulation',
    'CATE001',
    Icons.delete_outline,
    aiDetectable: true,
  ),
  ReportCategory(
    'Road Potholes',
    'CATE003',
    Icons.warning_amber_rounded,
    aiDetectable: true,
  ),
  ReportCategory('Blocked Drainage', 'CATE002', Icons.water_drop_outlined),
  ReportCategory('Flooding', 'CATE005', Icons.flood_outlined),
  ReportCategory('Blocked Pathways', 'CATE006', Icons.block_rounded),
  ReportCategory(
    'Damaged Electrical Posts',
    'CATE007',
    Icons.electrical_services_rounded,
  ),
  ReportCategory('Noise Disturbance', 'CATE008', Icons.volume_up_outlined),
  ReportCategory('Others', 'CATE004', Icons.more_horiz_rounded),
];

/// Names of all categories, in form order.
List<String> get reportCategoryNames =>
    reportCategories.map((c) => c.name).toList(growable: false);

ReportCategory? reportCategoryNamed(String? name) {
  for (final category in reportCategories) {
    if (category.name == name) return category;
  }
  return null;
}

/// Category IDs as saved in the database, looked up by name from
/// get_categories.php. The first three categories always use their
/// long-standing IDs; the newer ones use the server's ID for the same
/// name (if the database gave one of them another ID).
class ReportCategoryIds {
  ReportCategoryIds._();

  static final Map<String, String> _serverIds = {};
  static Future<void>? _loading;

  /// Loads the server's list once (again after a failure).
  static Future<void> load() {
    return _loading ??= _fetch().then((ok) {
      if (!ok) _loading = null;
    });
  }

  static Future<bool> _fetch() async {
    try {
      final response = await http
          .get(
            Uri.parse('$apiBaseUrl/get_categories.php'),
            headers: AuthSession.headers(),
          )
          .timeout(const Duration(seconds: 15));
      final decoded = jsonDecode(response.body);
      if (response.statusCode != 200 ||
          decoded is! Map ||
          decoded['success'] != true ||
          decoded['data'] is! List) {
        return false;
      }
      for (final row in decoded['data'] as List) {
        if (row is! Map) continue;
        final id = row['categoryID']?.toString().trim() ?? '';
        final name = row['categoryName']?.toString().trim().toLowerCase();
        if (id.isNotEmpty && name != null && name.isNotEmpty) {
          _serverIds[name] = id;
        }
      }
      return true;
    } catch (e) {
      debugPrint('[Categories] load failed: $e');
      return false;
    }
  }

  /// categoryID to send for [name]; Others for anything unknown.
  static String idFor(String name) {
    final category = reportCategoryNamed(name);
    if (category == null) return 'CATE004';
    if (category.aiDetectable || category.name == 'Others') {
      return category.fallbackId;
    }
    return _serverIds[category.name.toLowerCase()] ?? category.fallbackId;
  }
}
