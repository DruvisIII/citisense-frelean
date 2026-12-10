import 'dart:async';
import 'dart:convert';
import 'dart:io';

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
      // A real 1x1 PNG, so the photo preview can decode it.
      base64Decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=',
      ),
      name: 'photo.png',
      mimeType: 'image/png',
    );
  }
}

const _disclaimer =
    'AI predictions may not always be accurate. Please review the '
    'suggested category and manually select the correct one if needed.';

void main() {
  setUp(() {
    SharedPreferences.setMockInitialValues({});
    ImagePickerPlatform.instance = _FakePicker();
    // Answer the gallery "media location" permission request.
    TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger
        .setMockMethodCallHandler(
          const MethodChannel('flutter.baseflow.com/permissions/methods'),
          (call) async => <int, int>{},
        );
  });

  // The overlay has a looping animation, so step through frames instead of
  // waiting for everything to stop.
  Future<void> settle(WidgetTester tester) async {
    for (var i = 0; i < 15; i++) {
      await tester.pump(const Duration(milliseconds: 100));
    }
  }

  Future<void> openOverlay(WidgetTester tester) async {
    tester.view.physicalSize = const Size(360 * 3, 800 * 3);
    tester.view.devicePixelRatio = 3;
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

  Future<void> pickPhoto(WidgetTester tester) async {
    await tester.ensureVisible(find.text('Tap to upload a photo'));
    await settle(tester);
    await tester.tap(find.text('Tap to upload a photo'));
    await settle(tester);
    await tester.tap(find.text('Choose from Gallery'));
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 300));
  }

  Future<void> chooseCategory(WidgetTester tester, String category) async {
    await tester.ensureVisible(find.byType(DropdownButtonFormField<String>));
    await tester.tap(find.byType(DropdownButtonFormField<String>));
    await settle(tester);
    await tester.tap(find.text(category).last);
    await settle(tester);
  }

  String shownCategory(WidgetTester tester) {
    final field = tester.widget<DropdownButton<String>>(
      find.byType(DropdownButton<String>),
    );
    return field.value ?? '';
  }

  http.Response aiSays(String category) => http.Response(
    jsonEncode({
      'success': true,
      'model': 'Roboflow',
      'category': category,
      'reason': 'Roboflow detected road potholes.',
      'confidence': 0.87,
    }),
    200,
  );

  testWidgets('Categories offered: the original three and the new five', (
    tester,
  ) async {
    await openOverlay(tester);
    await tester.ensureVisible(find.byType(DropdownButtonFormField<String>));
    await tester.tap(find.byType(DropdownButtonFormField<String>));
    await settle(tester);
    for (final c in [
      'Waste Accumulation',
      'Road Potholes',
      'Blocked Drainage',
      'Flooding',
      'Blocked Pathways',
      'Damaged Electrical Posts',
      'Noise Disturbance',
      'Others',
    ]) {
      expect(find.text(c), findsWidgets);
    }
  });

  testWidgets('A new category can be chosen by hand', (tester) async {
    await openOverlay(tester);
    await chooseCategory(tester, 'Noise Disturbance');
    expect(shownCategory(tester), 'Noise Disturbance');
    expect(tester.takeException(), isNull);
  });

  testWidgets('The AI cannot suggest a category it was not trained on', (
    tester,
  ) async {
    await http.runWithClient(() async {
      await openOverlay(tester);
      await pickPhoto(tester);
      await settle(tester);
      // Flooding is chosen by residents only: an AI answer of "Flooding"
      // is not used; like any unknown answer it becomes "Others".
      expect(shownCategory(tester), 'Others');
      // The resident can still pick Flooding themselves.
      await chooseCategory(tester, 'Flooding');
      expect(shownCategory(tester), 'Flooding');
    }, () => MockClient((_) async => aiSays('Flooding')));
  });

  testWidgets('No disclaimer before a photo is chosen', (tester) async {
    await openOverlay(tester);
    expect(find.text(_disclaimer), findsNothing);
    expect(find.text('You can change the category if needed.'), findsOneWidget);
  });

  testWidgets('AI suggestion is shown with the disclaimer and stays editable', (
    tester,
  ) async {
    await http.runWithClient(() async {
      await openOverlay(tester);
      await pickPhoto(tester);
      await settle(tester);

      // The AI's category is filled in, marked as a suggestion, with the
      // reminder right under the field.
      expect(shownCategory(tester), 'Road Potholes');
      expect(find.text('AI Suggestion'), findsOneWidget);
      expect(find.text(_disclaimer), findsOneWidget);
      expect(find.byIcon(Icons.info_outline_rounded), findsOneWidget);

      // The resident changes it: their choice is kept and noted.
      await chooseCategory(tester, 'Waste Accumulation');
      expect(shownCategory(tester), 'Waste Accumulation');
      expect(find.text('AI Suggestion'), findsNothing);
      expect(
        find.text(
          'Your choice will be submitted (AI suggested: Road Potholes).',
        ),
        findsOneWidget,
      );
      expect(tester.takeException(), isNull);
    }, () => MockClient((_) async => aiSays('Road Potholes')));
  });

  testWidgets('A late AI result does not replace the resident\'s choice', (
    tester,
  ) async {
    final aiReply = Completer<http.Response>();
    await http.runWithClient(() async {
      await openOverlay(tester);
      await pickPhoto(tester);

      // The AI is still working; the field can already be changed.
      expect(find.text('AI is analyzing the photo...'), findsWidgets);
      await chooseCategory(tester, 'Waste Accumulation');

      aiReply.complete(aiSays('Road Potholes'));
      await settle(tester);

      expect(shownCategory(tester), 'Waste Accumulation');
      expect(
        find.text(
          'Your choice will be submitted (AI suggested: Road Potholes).',
        ),
        findsOneWidget,
      );
    }, () => MockClient((_) => aiReply.future));
  });

  testWidgets('Disclaimer fits on a small phone with large text', (
    tester,
  ) async {
    await http.runWithClient(() async {
      tester.view.physicalSize = const Size(320 * 3, 640 * 3);
      tester.view.devicePixelRatio = 3;
      addTearDown(tester.view.reset);
      await tester.pumpWidget(
        MaterialApp(
          theme: AppTheme.light,
          builder: (context, child) => MediaQuery(
            data: MediaQuery.of(
              context,
            ).copyWith(textScaler: const TextScaler.linear(1.3)),
            child: child!,
          ),
          home: const Scaffold(
            body: ReportIssueOverlay(userID: 'USR001', barangayID: 'B1'),
          ),
        ),
      );
      await tester.pump(const Duration(milliseconds: 300));
      await pickPhoto(tester);
      await settle(tester);
      await tester.ensureVisible(find.text(_disclaimer));
      await settle(tester);
      expect(find.text(_disclaimer), findsOneWidget);
      expect(tester.takeException(), isNull);
    }, () => MockClient((_) async => aiSays('Road Potholes')));
  });

  // What the resident reads after the AI looked at the photo.
  final outcomes = <String, (Future<http.Response> Function(), String)>{
    'matched': (
      () async => aiSays('Road Potholes'),
      'This photo looks like road potholes. '
          'Please check that this is right before you submit.',
    ),
    'no detection': (
      () async => http.Response(
        jsonEncode({
          'success': true,
          'result': 'no_detection',
          'category': 'Others',
          'reason': 'x',
        }),
        200,
      ),
      "We couldn't find an issue in this photo. "
          'Please choose the category that fits best.',
    ),
    'not sure': (
      () async => http.Response(
        jsonEncode({
          'success': true,
          'result': 'low_confidence',
          'category': 'Others',
          'reason': 'x',
        }),
        200,
      ),
      "We're not sure what this photo shows. "
          'Please choose the category that fits best.',
    ),
    'unrecognized issue': (
      () async => http.Response(
        jsonEncode({
          'success': true,
          'result': 'unmapped',
          'category': 'Others',
          'reason': 'x',
        }),
        200,
      ),
      "This doesn't look like one of the listed issues. "
          'Please choose the category that fits best.',
    ),
    'older server (technical reason)': (
      () async => http.Response(
        jsonEncode({
          'success': true,
          'category': 'Others',
          'reason': 'The detection confidence is below 0.70.',
        }),
        200,
      ),
      "We couldn't tell what issue this photo shows. "
          'Please choose the category that fits best.',
    ),
    'AI service down': (
      () async => http.Response(
        jsonEncode({
          'success': false,
          'message': 'HTTP 503 from serverless.roboflow.com',
        }),
        502,
      ),
      "We couldn't check the photo right now. "
          'Please choose the category yourself.',
    ),
    'offline': (
      () async => throw const SocketException('Failed host lookup'),
      "We couldn't check the photo because you're not connected to the "
          'internet. Please choose the category yourself.',
    ),
  };

  for (final entry in outcomes.entries) {
    testWidgets('AI message, ${entry.key}: plain words, nothing technical', (
      tester,
    ) async {
      await http.runWithClient(() async {
        await openOverlay(tester);
        await pickPhoto(tester);
        await settle(tester);
        expect(find.text(entry.value.$2), findsOneWidget);
        expect(find.textContaining('Roboflow'), findsNothing);
        expect(find.textContaining('0.70'), findsNothing);
        expect(find.textContaining('503'), findsNothing);
        expect(find.textContaining('Exception'), findsNothing);
        expect(tester.takeException(), isNull);
      }, () => MockClient((_) => entry.value.$1()));
    });
  }
}
