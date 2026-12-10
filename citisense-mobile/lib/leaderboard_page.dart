import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:http/http.dart' as http;

import 'package:citisense/api_client.dart';
import 'package:citisense/api_config.dart';
import 'package:citisense/app_theme.dart';
import 'package:citisense/auth_session.dart';
import 'package:citisense/friendly_errors.dart';
import 'package:citisense/live_updates.dart';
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

/// What get_leaderboard.php returns.
class LeaderboardData {
  const LeaderboardData({
    required this.barangayName,
    required this.myRank,
    required this.myPoints,
    required this.originalPoints,
    required this.duplicatePoints,
    required this.leaders,
  });

  final String barangayName;
  final int? myRank;
  final int myPoints;
  final int originalPoints;
  final int duplicatePoints;
  final List<LeaderboardEntry> leaders;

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

// ============================================================
// LEADERBOARD PAGE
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
      appBar: AppBar(
        backgroundColor: AppColors.background,
        surfaceTintColor: Colors.transparent,
        titleSpacing: 0,
        title: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            const Text(
              'Leaderboard',
              style: TextStyle(
                fontFamily: appHeadingFontFamily,
                fontWeight: FontWeight.w800,
                fontSize: 18,
                color: AppColors.ink,
              ),
            ),
            Text(
              (data?.barangayName ?? '').isNotEmpty
                  ? 'Barangay ${data!.barangayName}'
                  : 'Your barangay',
              maxLines: 1,
              overflow: TextOverflow.ellipsis,
              style: const TextStyle(
                fontFamily: appFontFamily,
                fontSize: 12.5,
                color: AppColors.textSecondary,
              ),
            ),
          ],
        ),
        actions: [
          IconButton(
            tooltip: 'Refresh',
            onPressed: _loading ? null : _load,
            icon: const Icon(Icons.refresh_rounded, color: AppColors.primary),
          ),
        ],
      ),
      body: SafeArea(
        top: false,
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
                child: _buildList(data!),
              ),
      ),
    );
  }

  Widget _buildList(LeaderboardData data) {
    return Center(
      child: ConstrainedBox(
        // Readable width on tablets and in landscape.
        constraints: const BoxConstraints(maxWidth: 640),
        child: ListView(
          physics: const AlwaysScrollableScrollPhysics(),
          padding: const EdgeInsets.fromLTRB(20, 8, 20, 28),
          children: [
            _MyPointsCard(data: data),
            const SizedBox(height: 22),
            const Text(
              'Top residents',
              style: TextStyle(
                fontFamily: appHeadingFontFamily,
                fontSize: 16,
                fontWeight: FontWeight.w800,
                color: AppColors.ink,
              ),
            ),
            const SizedBox(height: 10),
            if (data.leaders.isEmpty)
              _emptyCard()
            else
              for (final entry in data.leaders) ...[
                _LeaderboardRow(entry: entry),
                const SizedBox(height: 8),
              ],
          ],
        ),
      ),
    );
  }

  Widget _emptyCard() {
    return Container(
      padding: const EdgeInsets.all(22),
      decoration: BoxDecoration(
        color: AppColors.surface,
        borderRadius: BorderRadius.circular(AppRadius.lg),
        border: Border.all(color: AppColors.border),
      ),
      child: const Column(
        children: [
          Icon(
            Icons.emoji_events_outlined,
            size: 40,
            color: AppColors.textMuted,
          ),
          SizedBox(height: 10),
          Text(
            'No points yet. Residents earn points when the barangay '
            'accepts their reports.',
            textAlign: TextAlign.center,
            style: TextStyle(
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

// ============================================================
// "YOUR POINTS" CARD
// ============================================================

class _MyPointsCard extends StatelessWidget {
  const _MyPointsCard({required this.data});

  final LeaderboardData data;

  @override
  Widget build(BuildContext context) {
    final rank = data.myRank;
    return Container(
      padding: const EdgeInsets.all(16),
      decoration: BoxDecoration(
        color: AppColors.surface,
        borderRadius: BorderRadius.circular(AppRadius.lg),
        border: Border.all(color: AppColors.primaryBorder),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              const CircleAvatar(
                radius: 23,
                backgroundColor: AppColors.primarySoft,
                child: Icon(
                  Icons.emoji_events_rounded,
                  color: AppColors.primary,
                  size: 24,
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
                        fontSize: 12.5,
                        color: AppColors.textSecondary,
                      ),
                    ),
                    Text(
                      '${data.myPoints}',
                      style: const TextStyle(
                        fontFamily: appHeadingFontFamily,
                        fontSize: 24,
                        fontWeight: FontWeight.w800,
                        color: AppColors.ink,
                      ),
                    ),
                  ],
                ),
              ),
              Text(
                rank == null ? 'Not ranked yet' : 'Rank #$rank',
                style: TextStyle(
                  fontFamily: appHeadingFontFamily,
                  fontSize: 15,
                  fontWeight: FontWeight.w800,
                  color: rank == null
                      ? AppColors.textSecondary
                      : AppColors.primary,
                ),
              ),
            ],
          ),
          const SizedBox(height: 12),
          const Divider(height: 1, color: AppColors.divider),
          const SizedBox(height: 10),
          Text(
            'Main report: +${data.originalPoints}  ·  '
            'Duplicate report: +${data.duplicatePoints}\n'
            'Points are given once your barangay accepts the report, '
            'and only once per problem.',
            style: const TextStyle(
              fontFamily: appFontFamily,
              fontSize: 12.5,
              height: 1.45,
              color: AppColors.textSecondary,
            ),
          ),
        ],
      ),
    );
  }
}

// ============================================================
// ONE RESIDENT
// ============================================================

class _LeaderboardRow extends StatelessWidget {
  const _LeaderboardRow({required this.entry});

  final LeaderboardEntry entry;

  static const _medals = {
    1: Color(0xFFD4A017),
    2: Color(0xFF94A3B8),
    3: Color(0xFFB87333),
  };

  @override
  Widget build(BuildContext context) {
    final medal = _medals[entry.rank];
    return Semantics(
      label:
          'Rank ${entry.rank}, ${entry.name}${entry.isMe ? ' (you)' : ''}, '
          '${entry.points} points',
      excludeSemantics: true,
      child: Container(
        padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
        decoration: BoxDecoration(
          color: entry.isMe ? AppColors.primarySoft : AppColors.surface,
          borderRadius: BorderRadius.circular(AppRadius.md),
          border: Border.all(
            color: entry.isMe ? AppColors.primary : AppColors.border,
            width: entry.isMe ? 1.4 : 1,
          ),
        ),
        child: Row(
          children: [
            SizedBox(
              width: 32,
              child: medal == null
                  ? Text(
                      '${entry.rank}',
                      textAlign: TextAlign.center,
                      style: const TextStyle(
                        fontFamily: appHeadingFontFamily,
                        fontSize: 15,
                        fontWeight: FontWeight.w800,
                        color: AppColors.textSecondary,
                      ),
                    )
                  : Icon(Icons.emoji_events_rounded, color: medal, size: 24),
            ),
            const SizedBox(width: 8),
            _Avatar(entry: entry),
            const SizedBox(width: 12),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    entry.isMe ? '${entry.name} (You)' : entry.name,
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: const TextStyle(
                      fontFamily: appHeadingFontFamily,
                      fontSize: 15,
                      fontWeight: FontWeight.w800,
                      color: AppColors.ink,
                    ),
                  ),
                  Text(
                    entry.reports == 1
                        ? '1 report counted'
                        : '${entry.reports} reports counted',
                    style: const TextStyle(
                      fontFamily: appFontFamily,
                      fontSize: 12,
                      color: AppColors.textSecondary,
                    ),
                  ),
                ],
              ),
            ),
            const SizedBox(width: 8),
            Text(
              _pointsLabel(entry.points),
              style: const TextStyle(
                fontFamily: appHeadingFontFamily,
                fontSize: 15,
                fontWeight: FontWeight.w800,
                color: AppColors.primary,
              ),
            ),
          ],
        ),
      ),
    );
  }
}

class _Avatar extends StatelessWidget {
  const _Avatar({required this.entry});

  final LeaderboardEntry entry;

  @override
  Widget build(BuildContext context) {
    final url = profileImageUrl(entry.profilePic);
    final initial = entry.name.isEmpty ? '?' : entry.name[0].toUpperCase();
    final fallback = Container(
      color: AppColors.primarySoft,
      alignment: Alignment.center,
      child: Text(
        initial,
        style: const TextStyle(
          fontFamily: appHeadingFontFamily,
          fontWeight: FontWeight.w800,
          fontSize: 16,
          color: AppColors.primary,
        ),
      ),
    );
    return ClipOval(
      child: SizedBox(
        width: 40,
        height: 40,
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
