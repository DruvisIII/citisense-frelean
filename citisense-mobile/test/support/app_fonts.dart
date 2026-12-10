import 'package:flutter/services.dart';

/// The app's real fonts, so heights are what a phone shows (the default
/// test font draws every letter as a wide square).
Future<void> loadAppFonts() async {
  for (final family in {
    'Nunito': ['Regular', 'Medium', 'SemiBold', 'Bold', 'ExtraBold', 'Black'],
    'Quicksand': ['Regular', 'Medium', 'SemiBold', 'Bold'],
  }.entries) {
    final loader = FontLoader(family.key);
    for (final weight in family.value) {
      loader.addFont(rootBundle.load('assets/fonts/${family.key}-$weight.ttf'));
    }
    await loader.load();
  }
  final icons = FontLoader('MaterialIcons')
    ..addFont(rootBundle.load('fonts/MaterialIcons-Regular.otf'));
  await icons.load();
}
