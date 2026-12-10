import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
// Comes with image_picker; used here only to fake the photo picker.
// ignore: depend_on_referenced_packages
import 'package:image_picker_platform_interface/image_picker_platform_interface.dart';
import 'package:shared_preferences/shared_preferences.dart';

import 'package:citisense/app_theme.dart';
import 'package:citisense/report_issue_overlay.dart';

/// Returns a tiny in-memory photo instead of opening the gallery.
class _FakePicker extends ImagePickerPlatform {
  @override
  Future<XFile?> getImageFromSource({
    required ImageSource source,
    ImagePickerOptions options = const ImagePickerOptions(),
  }) async {
    return XFile.fromData(
      base64Decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=',
      ),
      name: 'photo.png',
      mimeType: 'image/png',
    );
  }
}

/// An iPhone screen: logical size, pixel ratio, notch and home bar.
class _IPhone {
  const _IPhone(this.name, this.size, this.ratio, this.top, this.bottom);
  final String name;
  final Size size;
  final double ratio;
  final double top;
  final double bottom;
}

const _iPhones = [
  _IPhone('iPhone SE', Size(375, 667), 2, 20, 0),
  _IPhone('iPhone 15', Size(393, 852), 3, 59, 34),
  _IPhone('iPhone 15 Pro Max', Size(430, 932), 3, 59, 34),
];

const _disclaimer =
    'AI predictions may not always be accurate. Please review the '
    'suggested category and manually select the correct one if needed.';

void main() {
  late List<String> permissionCalls;

  setUp(() {
    SharedPreferences.setMockInitialValues({});
    ImagePickerPlatform.instance = _FakePicker();
    permissionCalls = [];
    TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger
        .setMockMethodCallHandler(
          const MethodChannel('flutter.baseflow.com/permissions/methods'),
          (call) async {
            permissionCalls.add(call.method);
            return <int, int>{};
          },
        );
  });

  Future<void> settle(WidgetTester tester) async {
    for (var i = 0; i < 15; i++) {
      await tester.pump(const Duration(milliseconds: 100));
    }
  }

  Future<void> openOverlay(WidgetTester tester, _IPhone phone) async {
    tester.view.physicalSize = phone.size * phone.ratio;
    tester.view.devicePixelRatio = phone.ratio;
    tester.view.padding = FakeViewPadding(
      top: phone.top * phone.ratio,
      bottom: phone.bottom * phone.ratio,
    );
    tester.view.viewPadding = tester.view.padding;
    addTearDown(tester.view.reset);
    await tester.pumpWidget(
      MaterialApp(
        theme: AppTheme.light,
        home: const Scaffold(
          body: ReportIssueOverlay(userID: 'USR001', barangayID: 'B1'),
        ),
      ),
    );
    await tester.pump(const Duration(milliseconds: 300));
  }

  Future<void> pickFromGallery(WidgetTester tester) async {
    await tester.ensureVisible(find.text('Tap to upload a photo'));
    await settle(tester);
    await tester.tap(find.text('Tap to upload a photo'));
    await settle(tester);
    await tester.tap(find.text('Choose from Gallery'));
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 300));
    await settle(tester);
  }

  http.Client aiClient() => MockClient(
    (_) async => http.Response(
      jsonEncode({
        'success': true,
        'model': 'Roboflow',
        'category': 'Road Potholes',
        'reason': 'Roboflow detected road potholes.',
        'confidence': 0.87,
      }),
      200,
    ),
  );

  for (final phone in _iPhones) {
    testWidgets(
      'Report form on ${phone.name}: photo, AI suggestion and disclaimer fit',
      (tester) async {
        await http.runWithClient(() async {
          await openOverlay(tester, phone);
          await pickFromGallery(tester);

          await tester.ensureVisible(find.text(_disclaimer));
          await settle(tester);
          expect(find.text('AI Suggestion'), findsOneWidget);
          expect(find.text(_disclaimer), findsOneWidget);
          expect(tester.takeException(), isNull);
        }, aiClient);
      },
      variant: TargetPlatformVariant.only(TargetPlatform.iOS),
    );
  }

  testWidgets(
    'iPhone: choosing from the gallery does not ask for the Android-only '
    'media location permission',
    (tester) async {
      await http.runWithClient(() async {
        await openOverlay(tester, _iPhones[1]);
        await pickFromGallery(tester);
        expect(permissionCalls, isEmpty);
      }, aiClient);
    },
    variant: TargetPlatformVariant.only(TargetPlatform.iOS),
  );

  testWidgets(
    'Android: choosing from the gallery still asks for media location',
    (tester) async {
      await http.runWithClient(() async {
        await openOverlay(tester, _iPhones[1]);
        await pickFromGallery(tester);
        expect(permissionCalls, contains('requestPermissions'));
      }, aiClient);
    },
    variant: TargetPlatformVariant.only(TargetPlatform.android),
  );
}
