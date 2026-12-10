import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:http/http.dart' as http;

import 'package:citisense/api_client.dart';
import 'package:citisense/api_config.dart';
import 'package:citisense/app_theme.dart';
import 'package:citisense/auth_session.dart';
import 'package:citisense/friendly_errors.dart';
import 'package:citisense/live_updates.dart';
import 'package:citisense/mascot.dart';
import 'package:citisense/my_reports.dart'; // ReportCategoryStyle
import 'package:citisense/ui_components.dart';

// ============================================================
// COMMUNITY LEADERBOARD
// ------------------------------------------------------------
// Residents of the barangay ranked by their points. Points are
// worked out on the server (admin site) when the barangay reviews
// reports; the app only shows them. The admin website's Leaderboard
// page uses the same ranking (rewards_core.php).
// ============================================================

/// One row of the leaderboard.
class LeaderboardEntry {
  const LeaderboardEntry({
    required this.rank,
    required this.userID,
    required this.name,
    required this.profilePic,
    required this.points,
    required this.reports,
    required this.isMe,
  });

  final int rank;
  final String userID;
  final String name;
  final String? profilePic;
  final int points;
  final int reports;
  final bool isMe;

  factory LeaderboardEntry.fromJson(Map json) {
    final first = json['firstName']?.toString().trim() ?? '';
    final last = json['lastName']?.toString().trim() ?? '';
    final pic = json['profilePic']?.toString().trim() ?? '';
    return LeaderboardEntry(
      rank: int.tryParse(json['rank']?.toString() ?? '') ?? 0,
      userID: json['userID']?.toString() ?? '',
      name: '$first $last'.trim().isEmpty ? 'Resident' : '$first $last'.trim(),
      profilePic: pic.isEmpty ? null : pic,
      points: int.tryParse(json['points']?.toString() ?? '') ?? 0,
      reports: int.tryParse(json['reports']?.toString() ?? '') ?? 0,
      isMe: json['isMe'] == true,
    );
  }
}

/// One change in the logged-in resident's points (points_log).
class PointsHistoryEntry {
  const PointsHistoryEntry({
    required this.reportID,
    required this.categoryName,
    required this.change,
    required this.label,
    required this.reason,
    required this.date,
  });

  final String reportID;
  final String categoryName;
  final int change;
  final String label;
  final String reason;
  final DateTime? date;

  factory PointsHistoryEntry.fromJson(Map json) => PointsHistoryEntry(
    reportID: json['reportID']?.toString() ?? '',
    categoryName: json['categoryName']?.toString().trim() ?? '',
    change: int.tryParse(json['change']?.toString() ?? '') ?? 0,
    label: json['label']?.toString().trim() ?? '',
    reason: json['reason']?.toString().trim() ?? '',
    date: parseApiTime(json['date']),
  );
}

/// What get_leaderboard.php returns.
class LeaderboardData {
  const LeaderboardData({
    required this.barangayName,
    required this.myRank,
    required this.myPoints,
    required this.originalPoints,
    required this.duplicatePoints,
    required this.leaders,
    this.history = const [],
  });

  final String barangayName;
  final int? myRank;
  final int myPoints;
  final int originalPoints;
  final int duplicatePoints;
  final List<LeaderboardEntry> leaders;

  /// The logged-in resident's own points history (the server only sends
  /// the history of the user whose session made the request).
  final List<PointsHistoryEntry> history;

  factory LeaderboardData.fromJson(Map data) {
    final me = data['me'] is Map ? data['me'] as Map : const {};
    final values = data['pointValues'] is Map
        ? data['pointValues'] as Map
        : const {};
    return LeaderboardData(
      barangayName: data['barangayName']?.toString() ?? '',
      myRank: int.tryParse(me['rank']?.toString() ?? ''),
      myPoints: int.tryParse(me['points']?.toString() ?? '') ?? 0,
      originalPoints: int.tryParse(values['original']?.toString() ?? '') ?? 0,
      duplicatePoints: int.tryParse(values['duplicate']?.toString() ?? '') ?? 0,
      leaders: (data['leaders'] is List ? data['leaders'] as List : const [])
          .whereType<Map>()
          .map(LeaderboardEntry.fromJson)
          .toList(),
      history:
          (data['myHistory'] is List ? data['myHistory'] as List : const [])
              .whereType<Map>()
              .map(PointsHistoryEntry.fromJson)
              .toList(),
    );
  }

  /// Loads the leaderboard of [userID]'s barangay. Throws a message that
  /// is safe to show.
  static Future<LeaderboardData> fetch(String userID) async {
    final http.Response response;
    try {
      response = await http
          .get(
            Uri.parse(
              '$apiBaseUrl/get_leaderboard.php'
              '?userID=${Uri.encodeQueryComponent(userID)}',
            ),
            headers: AuthSession.headers(),
          )
          .timeout(const Duration(seconds: 20));
    } catch (e) {
      debugPrint('[Leaderboard] $e');
      throw FriendlyErrors.fromException(e);
    }
    if (ApiClient.checkSession(response)) {
      throw 'Your session has expired. Please log in again.';
    }
    Object? decoded;
    try {
      decoded = jsonDecode(response.body);
    } on FormatException {
      decoded = null;
    }
    if (response.statusCode != 200 ||
        decoded is! Map ||
        decoded['success'] != true ||
        decoded['data'] is! Map) {
      throw FriendlyErrors.fromResponse(response);
    }
    return LeaderboardData.fromJson(decoded['data'] as Map);
  }
}

String _pointsLabel(int points) => points == 1 ? '1 pt' : '$points pts';

/// Gold, silver and bronze accents for ranks 1–3 (null for the rest).
Color? _medalColor(int rank) => const {
  1: Color(0xFFD4A017),
  2: Color(0xFF94A3B8),
  3: Color(0xFFB87333),
}[rank];

// ============================================================
// LEADERBOARD PAGE
// ------------------------------------------------------------
//   Header (same as the main pages) · Your points card
//   [ All Leaderboard | My Points ]      (same toggle as My Reports)
//   All Leaderboard: top 3 podium, then everyone else ranked
//   My Points:       your own points history (private: the server
//                    sends only the signed-in resident's history)
// ============================================================

class LeaderboardPage extends StatefulWidget {
  const LeaderboardPage({super.key, required this.userID});

  final String userID;

  @override
  State<LeaderboardPage> createState() => _LeaderboardPageState();
}

class _LeaderboardPageState extends State<LeaderboardPage> {
  LeaderboardData? _data;
  String? _error;
  bool _loading = true;
  int _tab = 0; // 0 = All Leaderboard, 1 = My Points

  @override
  void initState() {
    super.initState();
    _load();
    // Points change when the barangay reviews reports: reload with the
    // app's usual live updates (push, foreground, every 20 seconds).
    LiveUpdates.instance.changes.addListener(_silentReload);
  }

  @override
  void dispose() {
    LiveUpdates.instance.changes.removeListener(_silentReload);
    super.dispose();
  }

  void _silentReload() => _load(silent: true);

  Future<void> _load({bool silent = false}) async {
    if (!silent) {
      setState(() {
        _loading = true;
        _error = null;
      });
    }
    try {
      final data = await LeaderboardData.fetch(widget.userID);
      if (!mounted) return;
      setState(() {
        _data = data;
        _error = null;
        _loading = false;
      });
    } catch (e) {
      if (!mounted) return;
      setState(() {
        _loading = false;
        // A failed background refresh keeps the list on screen.
        if (!silent || _data == null) _error = e.toString();
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    final data = _data;
    return Scaffold(
      backgroundColor: AppColors.background,
      // The page header (with its own back button) shows once the data is
      // here; until then a plain bar keeps the way back.
      appBar: data == null
          ? AppBar(
              backgroundColor: AppColors.background,
              surfaceTintColor: Colors.transparent,
            )
          : null,
      body: SafeArea(
        top: data != null,
        child: _loading && data == null
            ? const Center(child: CitiSenseLoadingView())
            : _error != null && data == null
            ? Center(
                child: SingleChildScrollView(
                  child: CitiErrorState(message: _error!, onRetry: _load),
                ),
              )
            : RefreshIndicator(
                onRefresh: _load,
                color: AppColors.primary,
                child: _buildContent(data!),
              ),
      ),
    );
  }

  Widget _buildContent(LeaderboardData data) {
    return Center(
      child: ConstrainedBox(
        // Readable width on tablets and in landscape.
        constraints: const BoxConstraints(maxWidth: 640),
        child: ListView(
          physics: const AlwaysScrollableScrollPhysics(),
          padding: const EdgeInsets.fromLTRB(
            20,
            CitiPageHeader.topPadding,
            20,
            28,
          ),
          children: [
            _buildHeader(data),
            const SizedBox(height: CitiPageHeader.contentGap),
            _MyPointsCard(data: data),
            const SizedBox(height: 18),
            SlidingToggle(
              labels: const ['All Leaderboard', 'My Points'],
              selectedIndex: _tab,
              onChanged: (index) => setState(() => _tab = index),
              boxShadow: AppShadows.soft,
            ),
            const SizedBox(height: 20),
            AppMotion.fadeSwitcher(
              contentKey: _tab,
              child: _tab == 0
                  ? _buildLeaderboard(data)
                  : _buildMyPoints(data),
            ),
          ],
        ),
      ),
    );
  }

  /// Same header as the app's main pages (scenery, eyebrow, title,
  /// description, mascot), with round back and refresh buttons on the
  /// scenery.
  Widget _buildHeader(LeaderboardData data) {
    final barangay = data.barangayName.isEmpty
        ? 'your barangay'
        : 'Barangay ${data.barangayName}';
    final points = data.myPoints == 1 ? '1 point' : '${data.myPoints} points';
    return Stack(
      clipBehavior: Clip.none,
      children: [
        CitiPageHeader(
          eyebrow: data.myRank == null
              ? points
              : 'Rank #${data.myRank} · $points',
          title: 'Leaderboard',
          description: "See who's helping $barangay the most.",
          mascot: const _TrophyMascot(),
        ),
        if (Navigator.of(context).canPop())
          Positioned(
            left: 0,
            top: 2,
            child: _RoundIconButton(
              icon: Icons.arrow_back,
              tooltip: 'Back',
              onPressed: () => Navigator.of(context).maybePop(),
            ),
          ),
        Positioned(
          right: 0,
          top: 2,
          child: _RoundIconButton(
            icon: Icons.refresh_rounded,
            tooltip: 'Refresh',
            onPressed: _loading ? null : _load,
          ),
        ),
      ],
    );
  }

  // ---------------------------------------------- All Leaderboard

  Widget _buildLeaderboard(LeaderboardData data) {
    final leaders = data.leaders;
    final rest = leaders.length > 3 ? leaders.sublist(3) : const [];
    return Column(
      key: const ValueKey('leaderboard-all'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        const _SectionTitle('Top residents'),
        const SizedBox(height: 10),
        if (leaders.isEmpty)
          _emptyCard(
            icon: Icons.emoji_events_outlined,
            message:
                'No points yet. Residents earn points when the barangay '
                'accepts their reports.',
          )
        else ...[
          _TopThree(leaders: leaders.take(3).toList()),
          if (rest.isNotEmpty) const SizedBox(height: 12),
          for (final entry in rest) ...[
            _LeaderboardRow(entry: entry),
            const SizedBox(height: 10),
          ],
        ],
        const SizedBox(height: 14),
        const Text(
          'Points are given once your barangay accepts the report, and '
          'only once per problem.',
          textAlign: TextAlign.center,
          style: TextStyle(
            fontFamily: appFontFamily,
            fontSize: 12.5,
            height: 1.45,
            color: AppColors.textMuted,
          ),
        ),
      ],
    );
  }

  // ---------------------------------------------- My Points

  Widget _buildMyPoints(LeaderboardData data) {
    return Column(
      key: const ValueKey('leaderboard-mine'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        const _SectionTitle('Points history'),
        const SizedBox(height: 10),
        if (data.history.isEmpty)
          _emptyCard(
            icon: Icons.history_rounded,
            message:
                'No points yet. When the barangay accepts your report, '
                'the points you earn are listed here.',
          )
        else
          for (final entry in data.history) ...[
            _HistoryRow(entry: entry),
            const SizedBox(height: 8),
          ],
      ],
    );
  }

  Widget _emptyCard({required IconData icon, required String message}) {
    return Container(
      padding: const EdgeInsets.all(22),
      decoration: BoxDecoration(
        color: AppColors.surface,
        borderRadius: BorderRadius.circular(AppRadius.lg),
        border: Border.all(color: AppColors.border),
      ),
      child: Column(
        children: [
          Icon(icon, size: 40, color: AppColors.textMuted),
          const SizedBox(height: 10),
          Text(
            message,
            textAlign: TextAlign.center,
            style: const TextStyle(
              fontFamily: appFontFamily,
              fontSize: 13.5,
              height: 1.45,
              color: AppColors.textSecondary,
            ),
          ),
        ],
      ),
    );
  }
}

class _SectionTitle extends StatelessWidget {
  const _SectionTitle(this.text);

  final String text;

  @override
  Widget build(BuildContext context) => Text(
    text,
    style: const TextStyle(
      fontFamily: appHeadingFontFamily,
      fontSize: 16,
      fontWeight: FontWeight.w800,
      color: AppColors.ink,
    ),
  );
}

// ============================================================
// TOP 3 (podium: 2nd · 1st · 3rd)
// ------------------------------------------------------------
// The first three rows of the same ranking as the list below, so
// names, ranks and points always match it.
// ============================================================

class _TopThree extends StatelessWidget {
  const _TopThree({required this.leaders});

  final List<LeaderboardEntry> leaders;

  @override
  Widget build(BuildContext context) {
    // Podium order: 2nd on the left, 1st in the middle, 3rd on the right.
    final slots = <(LeaderboardEntry?, double)>[
      (leaders.length > 1 ? leaders[1] : null, 54),
      (leaders.first, 78),
      (leaders.length > 2 ? leaders[2] : null, 40),
    ];

    return Container(
      padding: const EdgeInsets.fromLTRB(10, 18, 10, 0),
      decoration: BoxDecoration(
        color: AppColors.surface,
        borderRadius: BorderRadius.circular(AppRadius.lg),
        border: Border.all(color: AppColors.primaryBorder),
        boxShadow: AppShadows.soft,
      ),
      clipBehavior: Clip.antiAlias,
      child: LayoutBuilder(
        builder: (context, constraints) {
          // Avatars scale with the screen width (small phones to tablets).
          final column = constraints.maxWidth / 3;
          final avatar = (column * 0.46).clamp(44.0, 72.0);
          return Row(
            crossAxisAlignment: CrossAxisAlignment.end,
            children: [
              for (final (entry, pedestal) in slots)
                Expanded(
                  child: entry == null
                      ? const SizedBox.shrink()
                      : _PodiumPlace(
                          entry: entry,
                          avatarSize: entry == leaders.first
                              ? avatar + 12
                              : avatar,
                          pedestalHeight: pedestal,
                        ),
                ),
            ],
          );
        },
      ),
    );
  }
}

class _PodiumPlace extends StatelessWidget {
  const _PodiumPlace({
    required this.entry,
    required this.avatarSize,
    required this.pedestalHeight,
  });

  final LeaderboardEntry entry;
  final double avatarSize;
  final double pedestalHeight;

  @override
  Widget build(BuildContext context) {
    final medal = _medalColor(entry.rank) ?? AppColors.primary;
    return Semantics(
      label:
          'Rank ${entry.rank}, ${entry.name}${entry.isMe ? ' (you)' : ''}, '
          '${entry.points} points',
      excludeSemantics: true,
      child: Padding(
        padding: const EdgeInsets.symmetric(horizontal: 4),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Icon(
              Icons.emoji_events_rounded,
              color: medal,
              size: entry.rank == 1 ? 26 : 20,
            ),
            const SizedBox(height: 4),
            Container(
              padding: const EdgeInsets.all(3),
              decoration: BoxDecoration(
                shape: BoxShape.circle,
                border: Border.all(color: medal, width: 2.5),
              ),
              child: _Avatar(entry: entry, size: avatarSize),
            ),
            const SizedBox(height: 8),
            Text(
              entry.name,
              textAlign: TextAlign.center,
              maxLines: 2,
              overflow: TextOverflow.ellipsis,
              style: TextStyle(
                fontFamily: appHeadingFontFamily,
                fontSize: 13.5,
                height: 1.25,
                fontWeight: FontWeight.w800,
                color: entry.isMe ? AppColors.primary : AppColors.ink,
              ),
            ),
            if (entry.isMe) ...[
              const SizedBox(height: 3),
              const _YouBadge(),
            ],
            const SizedBox(height: 2),
            Text(
              _pointsLabel(entry.points),
              style: const TextStyle(
                fontFamily: appHeadingFontFamily,
                fontSize: 14,
                fontWeight: FontWeight.w800,
                color: AppColors.primary,
              ),
            ),
            const SizedBox(height: 10),
            // Pedestal: tallest for 1st place.
            Container(
              height: pedestalHeight,
              width: double.infinity,
              alignment: Alignment.center,
              decoration: BoxDecoration(
                color: medal.withValues(alpha: 0.14),
                borderRadius: const BorderRadius.vertical(
                  top: Radius.circular(AppRadius.sm),
                ),
                border: Border(top: BorderSide(color: medal, width: 3)),
              ),
              child: Text(
                '${entry.rank}',
                style: TextStyle(
                  fontFamily: appHeadingFontFamily,
                  fontSize: 20,
                  fontWeight: FontWeight.w800,
                  color: Color.lerp(medal, AppColors.ink, 0.35),
                ),
              ),
            ),
          ],
        ),
      ),
    );
  }
}

// ============================================================
// HEADER PARTS
// ============================================================

/// The mascot with a gold trophy beside it. It cheers (two jumps, then
/// excited stomps) each time the page opens, then rests on a thumbs-up.
class _TrophyMascot extends StatelessWidget {
  const _TrophyMascot();

  @override
  Widget build(BuildContext context) {
    return Stack(
      clipBehavior: Clip.none,
      children: [
        const Positioned.fill(
          child: CitiMascot(pose: MascotPose.cheer, backdrop: true),
        ),
        Positioned(
          top: 6,
          right: 8,
          child: Icon(
            Icons.emoji_events_rounded,
            size: 36,
            color: _medalColor(1),
          ),
        ),
      ],
    );
  }
}

/// White round button on the header scenery (back, refresh).
class _RoundIconButton extends StatelessWidget {
  const _RoundIconButton({
    required this.icon,
    required this.tooltip,
    required this.onPressed,
  });

  final IconData icon;
  final String tooltip;
  final VoidCallback? onPressed;

  @override
  Widget build(BuildContext context) {
    return DecoratedBox(
      decoration: BoxDecoration(
        color: AppColors.surface,
        shape: BoxShape.circle,
        boxShadow: AppShadows.soft,
      ),
      child: IconButton(
        tooltip: tooltip,
        onPressed: onPressed,
        icon: Icon(icon, color: AppColors.ink, size: 22),
      ),
    );
  }
}

// ============================================================
// "YOUR POINTS" CARD
// ------------------------------------------------------------
// Your total and rank, how far you are from the next place, and
// what each kind of report is worth.
// ============================================================

class _MyPointsCard extends StatelessWidget {
  const _MyPointsCard({required this.data});

  final LeaderboardData data;

  static String _pts(int n) => n == 1 ? '1 point' : '$n points';

  /// "You're on top! You're 230 points ahead of #2." and the like, from
  /// the same ranking as the list.
  (IconData, List<InlineSpan>) _standing() {
    const bold = TextStyle(fontWeight: FontWeight.w800, color: AppColors.ink);
    final rank = data.myRank;
    final mine = data.myPoints;
    if (rank == null) {
      return (
        Icons.flag_rounded,
        const [TextSpan(text: 'Report an issue to join the leaderboard.')],
      );
    }
    final others = data.leaders.where((e) => !e.isMe).toList();
    if (others.any((e) => e.points == mine)) {
      return (
        Icons.handshake_rounded,
        [TextSpan(text: "You're tied at #$rank. Keep reporting to pull ahead!")],
      );
    }
    final above = others.where((e) => e.points > mine).toList();
    if (above.isEmpty) {
      final below = others.where((e) => e.points < mine).toList();
      if (below.isEmpty) {
        return (
          Icons.celebration_rounded,
          const [TextSpan(text: "You're on top!")],
        );
      }
      final next = below.first; // highest below you (list is ranked)
      return (
        Icons.celebration_rounded,
        [
          const TextSpan(text: "You're on top! You're "),
          TextSpan(text: _pts(mine - next.points), style: bold),
          TextSpan(text: ' ahead of #${next.rank}.'),
        ],
      );
    }
    final target = above.last; // lowest above you
    return (
      Icons.trending_up_rounded,
      [
        TextSpan(text: _pts(target.points - mine), style: bold),
        TextSpan(text: ' more to reach #${target.rank}.'),
      ],
    );
  }

  @override
  Widget build(BuildContext context) {
    final rank = data.myRank;
    final (icon, message) = _standing();
    return Container(
      padding: const EdgeInsets.all(16),
      decoration: BoxDecoration(
        color: AppColors.surface,
        borderRadius: BorderRadius.circular(AppRadius.lg),
        border: Border.all(color: AppColors.primaryBorder),
        boxShadow: AppShadows.soft,
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              const CircleAvatar(
                radius: 26,
                backgroundColor: AppColors.primarySoft,
                child: Icon(
                  Icons.emoji_events_rounded,
                  color: AppColors.primary,
                  size: 26,
                ),
              ),
              const SizedBox(width: 14),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const Text(
                      'Your points',
                      style: TextStyle(
                        fontFamily: appFontFamily,
                        fontSize: 13,
                        color: AppColors.textSecondary,
                      ),
                    ),
                    FittedBox(
                      fit: BoxFit.scaleDown,
                      alignment: Alignment.centerLeft,
                      child: Text(
                        '${data.myPoints}',
                        style: const TextStyle(
                          fontFamily: appHeadingFontFamily,
                          fontSize: 30,
                          height: 1.15,
                          fontWeight: FontWeight.w900,
                          color: AppColors.ink,
                        ),
                      ),
                    ),
                  ],
                ),
              ),
              const SizedBox(width: 10),
              Container(
                constraints: const BoxConstraints(minWidth: 64),
                padding: const EdgeInsets.symmetric(
                  horizontal: 12,
                  vertical: 8,
                ),
                decoration: BoxDecoration(
                  color: rank == null
                      ? AppColors.surfaceMuted
                      : AppColors.primary,
                  borderRadius: BorderRadius.circular(AppRadius.sm),
                ),
                child: Column(
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    Text(
                      rank == null ? '—' : '#$rank',
                      style: TextStyle(
                        fontFamily: appHeadingFontFamily,
                        fontSize: 19,
                        height: 1.15,
                        fontWeight: FontWeight.w900,
                        color: rank == null
                            ? AppColors.textSecondary
                            : Colors.white,
                      ),
                    ),
                    Text(
                      rank == null ? 'Not ranked' : 'Rank',
                      style: TextStyle(
                        fontFamily: appFontFamily,
                        fontSize: 11.5,
                        fontWeight: FontWeight.w600,
                        color: rank == null
                            ? AppColors.textSecondary
                            : Colors.white,
                      ),
                    ),
                  ],
                ),
              ),
            ],
          ),
          const SizedBox(height: 14),
          const Divider(height: 1, color: AppColors.divider),
          const SizedBox(height: 12),
          Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Icon(icon, size: 18, color: AppColors.primary),
              const SizedBox(width: 8),
              Expanded(
                child: Text.rich(
                  TextSpan(children: message),
                  style: const TextStyle(
                    fontFamily: appFontFamily,
                    fontSize: 13.5,
                    height: 1.4,
                    color: AppColors.textSecondary,
                  ),
                ),
              ),
            ],
          ),
          const SizedBox(height: 12),
          Wrap(
            spacing: 8,
            runSpacing: 8,
            children: [
              _ValueChip(
                text: '+${data.originalPoints} Main report',
                color: AppColors.primary,
                background: AppColors.primarySoft,
              ),
              _ValueChip(
                text: '+${data.duplicatePoints} Duplicate report',
                color: AppColors.warning,
                background: AppColors.warningSoft,
              ),
            ],
          ),
        ],
      ),
    );
  }
}

class _ValueChip extends StatelessWidget {
  const _ValueChip({
    required this.text,
    required this.color,
    required this.background,
  });

  final String text;
  final Color color;
  final Color background;

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 6),
      decoration: BoxDecoration(
        color: background,
        borderRadius: BorderRadius.circular(999),
      ),
      child: Text(
        text,
        style: TextStyle(
          fontFamily: appHeadingFontFamily,
          fontSize: 12.5,
          fontWeight: FontWeight.w800,
          color: color,
        ),
      ),
    );
  }
}

/// Small "You" pill next to your own name.
class _YouBadge extends StatelessWidget {
  const _YouBadge();

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 7, vertical: 2),
      decoration: BoxDecoration(
        color: AppColors.primary,
        borderRadius: BorderRadius.circular(999),
      ),
      child: const Text(
        'You',
        style: TextStyle(
          fontFamily: appHeadingFontFamily,
          fontSize: 11,
          fontWeight: FontWeight.w800,
          color: Colors.white,
        ),
      ),
    );
  }
}

// ============================================================
// ONE POINTS CHANGE (My Points history)
// ============================================================

class _HistoryRow extends StatelessWidget {
  const _HistoryRow({required this.entry});

  final PointsHistoryEntry entry;

  @override
  Widget build(BuildContext context) {
    // Same icon and colors as the report's card on My Reports.
    final category = ReportCategoryStyle.of({
      'categoryName': entry.categoryName,
    });
    final gained = entry.change >= 0;
    final title = entry.categoryName.isEmpty
        ? 'Report ${entry.reportID}'
        : '${entry.categoryName} · ${entry.reportID}';
    final when = relativeTime(entry.date);

    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
      decoration: BoxDecoration(
        color: AppColors.surface,
        borderRadius: BorderRadius.circular(AppRadius.md),
        border: Border.all(color: AppColors.border),
      ),
      child: Row(
        children: [
          Container(
            width: 40,
            height: 40,
            decoration: BoxDecoration(
              color: category.softColor,
              shape: BoxShape.circle,
            ),
            child: Icon(category.icon, color: category.color, size: 20),
          ),
          const SizedBox(width: 12),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  title,
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: const TextStyle(
                    fontFamily: appHeadingFontFamily,
                    fontSize: 14.5,
                    fontWeight: FontWeight.w800,
                    color: AppColors.ink,
                  ),
                ),
                const SizedBox(height: 2),
                Text(
                  entry.reason.isEmpty ? entry.label : entry.reason,
                  maxLines: 2,
                  overflow: TextOverflow.ellipsis,
                  style: const TextStyle(
                    fontFamily: appFontFamily,
                    fontSize: 12.5,
                    height: 1.35,
                    color: AppColors.textSecondary,
                  ),
                ),
                if (when.isNotEmpty)
                  Text(
                    when,
                    style: const TextStyle(
                      fontFamily: appFontFamily,
                      fontSize: 11.5,
                      color: AppColors.textMuted,
                    ),
                  ),
              ],
            ),
          ),
          const SizedBox(width: 8),
          Text(
            gained ? '+${entry.change}' : '−${entry.change.abs()}',
            style: TextStyle(
              fontFamily: appHeadingFontFamily,
              fontSize: 16,
              fontWeight: FontWeight.w800,
              color: gained ? AppColors.success : AppColors.danger,
            ),
          ),
        ],
      ),
    );
  }
}

// ============================================================
// ONE RESIDENT (ranks 4 and below)
// ============================================================

class _LeaderboardRow extends StatelessWidget {
  const _LeaderboardRow({required this.entry});

  final LeaderboardEntry entry;

  @override
  Widget build(BuildContext context) {
    // Ties can share a medal place (e.g. two residents at #3).
    final medal = _medalColor(entry.rank);
    return Semantics(
      label:
          'Rank ${entry.rank}, ${entry.name}${entry.isMe ? ' (you)' : ''}, '
          '${entry.points} points',
      excludeSemantics: true,
      child: Container(
        padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
        decoration: BoxDecoration(
          color: AppColors.surface,
          borderRadius: BorderRadius.circular(AppRadius.lg),
          border: Border.all(
            color: entry.isMe ? AppColors.primary : AppColors.border,
            width: entry.isMe ? 1.4 : 1,
          ),
        ),
        child: Row(
          children: [
            Container(
              width: 36,
              height: 36,
              alignment: Alignment.center,
              decoration: BoxDecoration(
                color: medal?.withValues(alpha: 0.16) ?? AppColors.primarySoft,
                shape: BoxShape.circle,
              ),
              child: medal == null
                  ? FittedBox(
                      fit: BoxFit.scaleDown,
                      child: Text(
                        '${entry.rank}',
                        style: const TextStyle(
                          fontFamily: appHeadingFontFamily,
                          fontSize: 15,
                          fontWeight: FontWeight.w800,
                          color: AppColors.primary,
                        ),
                      ),
                    )
                  : Icon(Icons.emoji_events_rounded, color: medal, size: 20),
            ),
            const SizedBox(width: 10),
            _Avatar(entry: entry),
            const SizedBox(width: 12),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Row(
                    children: [
                      Flexible(
                        child: Text(
                          entry.name,
                          maxLines: 1,
                          overflow: TextOverflow.ellipsis,
                          style: const TextStyle(
                            fontFamily: appHeadingFontFamily,
                            fontSize: 15,
                            fontWeight: FontWeight.w800,
                            color: AppColors.ink,
                          ),
                        ),
                      ),
                      if (entry.isMe) ...[
                        const SizedBox(width: 6),
                        const _YouBadge(),
                      ],
                    ],
                  ),
                  Text(
                    entry.reports == 1
                        ? '1 report counted'
                        : '${entry.reports} reports counted',
                    style: const TextStyle(
                      fontFamily: appFontFamily,
                      fontSize: 12.5,
                      color: AppColors.textSecondary,
                    ),
                  ),
                ],
              ),
            ),
            const SizedBox(width: 8),
            Column(
              crossAxisAlignment: CrossAxisAlignment.end,
              children: [
                Text(
                  '${entry.points}',
                  style: const TextStyle(
                    fontFamily: appHeadingFontFamily,
                    fontSize: 19,
                    height: 1.1,
                    fontWeight: FontWeight.w900,
                    color: AppColors.primary,
                  ),
                ),
                Text(
                  entry.points == 1 ? 'pt' : 'pts',
                  style: const TextStyle(
                    fontFamily: appFontFamily,
                    fontSize: 11.5,
                    color: AppColors.textSecondary,
                  ),
                ),
              ],
            ),
          ],
        ),
      ),
    );
  }
}

class _Avatar extends StatelessWidget {
  const _Avatar({required this.entry, this.size = 40});

  final LeaderboardEntry entry;
  final double size;

  @override
  Widget build(BuildContext context) {
    final url = profileImageUrl(entry.profilePic);
    final initial = entry.name.isEmpty ? '?' : entry.name[0].toUpperCase();
    final fallback = Container(
      color: AppColors.primarySoft,
      alignment: Alignment.center,
      child: Text(
        initial,
        style: TextStyle(
          fontFamily: appHeadingFontFamily,
          fontWeight: FontWeight.w800,
          fontSize: size * 0.4,
          color: AppColors.primary,
        ),
      ),
    );
    return ClipOval(
      child: SizedBox(
        width: size,
        height: size,
        child: url == null
            ? fallback
            : Image.network(
                url,
                fit: BoxFit.cover,
                errorBuilder: (context, error, stack) => fallback,
              ),
      ),
    );
  }
}

// ============================================================
// HOME PAGE CARD: your points + opens the leaderboard
// ============================================================

class LeaderboardCard extends StatefulWidget {
  const LeaderboardCard({super.key, required this.userID});

  final String userID;

  @override
  State<LeaderboardCard> createState() => _LeaderboardCardState();
}

class _LeaderboardCardState extends State<LeaderboardCard> {
  LeaderboardData? _data;

  @override
  void initState() {
    super.initState();
    _load();
    LiveUpdates.instance.changes.addListener(_load);
  }

  @override
  void dispose() {
    LiveUpdates.instance.changes.removeListener(_load);
    super.dispose();
  }

  Future<void> _load() async {
    if (widget.userID.isEmpty) return;
    try {
      final data = await LeaderboardData.fetch(widget.userID);
      if (mounted) setState(() => _data = data);
    } catch (_) {
      // The card still opens the leaderboard, which shows the error.
    }
  }

  @override
  Widget build(BuildContext context) {
    final data = _data;
    final subtitle = data == null
        ? 'See who is helping the community most.'
        : data.myRank == null
        ? 'You have ${data.myPoints} points. Report an issue to join.'
        : 'You have ${data.myPoints} points · Rank #${data.myRank}';

    return Material(
      color: Colors.white,
      borderRadius: BorderRadius.circular(AppRadius.lg),
      clipBehavior: Clip.antiAlias,
      child: InkWell(
        onTap: () async {
          await Navigator.of(context).push(
            MaterialPageRoute<void>(
              builder: (_) => LeaderboardPage(userID: widget.userID),
            ),
          );
          _load();
        },
        child: Container(
          padding: const EdgeInsets.all(16),
          decoration: BoxDecoration(
            borderRadius: BorderRadius.circular(AppRadius.lg),
            border: Border.all(color: AppColors.primaryBorder),
          ),
          child: Row(
            children: [
              const CircleAvatar(
                radius: 23,
                backgroundColor: AppColors.primarySoft,
                child: Icon(
                  Icons.emoji_events_rounded,
                  color: primaryBlue,
                  size: 24,
                ),
              ),
              const SizedBox(width: 14),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const Text(
                      'Community leaderboard',
                      style: TextStyle(
                        fontFamily: appHeadingFontFamily,
                        fontSize: 16,
                        fontWeight: FontWeight.w800,
                        color: darkBlue,
                      ),
                    ),
                    const SizedBox(height: 4),
                    Text(
                      subtitle,
                      style: const TextStyle(
                        fontFamily: appFontFamily,
                        fontSize: 12.5,
                        height: 1.4,
                        color: textGrey,
                      ),
                    ),
                  ],
                ),
              ),
              const Icon(
                Icons.chevron_right_rounded,
                color: textGrey,
                size: 28,
              ),
            ],
          ),
        ),
      ),
    );
  }
}
