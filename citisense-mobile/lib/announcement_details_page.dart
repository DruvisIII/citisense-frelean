import 'dart:async';

import 'package:flutter/material.dart';

import 'package:citisense/api_client.dart';
import 'package:citisense/app_theme.dart';
import 'package:citisense/live_updates.dart';

// ============================================================
// ANNOUNCEMENT HELPERS
// ------------------------------------------------------------
// Shared by the Home announcement cards and the details page.
// ============================================================

/// Picture URLs of an announcement, as returned by get_announcements.php.
List<String> announcementImages(Map<String, dynamic> announcement) {
  final dynamic images = announcement['images'];
  final List<String> urls = [];

  if (images is List) {
    for (final image in images) {
      final url = image?.toString().trim() ?? '';
      if (url.isNotEmpty) urls.add(url);
    }
  }

  // Older API responses used a single image field.
  if (urls.isEmpty) {
    final single =
        (announcement['imageUrl'] ??
                announcement['image'] ??
                announcement['image_url'] ??
                '')
            .toString()
            .trim();
    if (single.isNotEmpty) urls.add(single);
  }

  return urls;
}

/// "November 23, 2026 · 09:05 AM", or '' when the date is missing.
String formatAnnouncementDateTime(dynamic value) {
  final DateTime? date = value is DateTime
      ? value.toLocal()
      : parseApiTime(value);
  if (date == null) return '';

  const months = [
    'January',
    'February',
    'March',
    'April',
    'May',
    'June',
    'July',
    'August',
    'September',
    'October',
    'November',
    'December',
  ];

  int hour = date.hour % 12;
  if (hour == 0) hour = 12;
  final minute = date.minute.toString().padLeft(2, '0');
  final period = date.hour >= 12 ? 'PM' : 'AM';

  return '${months[date.month - 1]} ${date.day.toString().padLeft(2, '0')}, '
      '${date.year} · ${hour.toString().padLeft(2, '0')}:$minute $period';
}

/// A network picture with a loading spinner and a "not available" fallback.
class AnnouncementNetworkImage extends StatelessWidget {
  final String url;
  final BoxFit fit;

  const AnnouncementNetworkImage({
    super.key,
    required this.url,
    this.fit = BoxFit.cover,
  });

  @override
  Widget build(BuildContext context) {
    return Image.network(
      url,
      fit: fit,
      loadingBuilder: (context, child, progress) {
        if (progress == null) return child;
        return Container(
          color: AppColors.primarySoft,
          alignment: Alignment.center,
          child: const SizedBox(
            width: 26,
            height: 26,
            child: CircularProgressIndicator(
              strokeWidth: 2.5,
              color: AppColors.primary,
            ),
          ),
        );
      },
      errorBuilder: (context, error, stackTrace) {
        return Container(
          color: AppColors.primarySoft,
          alignment: Alignment.center,
          child: const Icon(
            Icons.image_not_supported_outlined,
            size: 34,
            color: AppColors.textMuted,
          ),
        );
      },
    );
  }
}

// ============================================================
// ANNOUNCEMENT DETAILS PAGE
// ============================================================

class AnnouncementDetailsPage extends StatefulWidget {
  final Map<String, dynamic> announcement;

  /// The logged-in resident (needed for comments).
  final String userID;

  const AnnouncementDetailsPage({
    super.key,
    required this.announcement,
    required this.userID,
  });

  @override
  State<AnnouncementDetailsPage> createState() =>
      _AnnouncementDetailsPageState();
}

class _AnnouncementDetailsPageState extends State<AnnouncementDetailsPage> {
  final PageController _pageController = PageController();
  int _currentImage = 0;

  @override
  void dispose() {
    _pageController.dispose();
    super.dispose();
  }

  void _openFullScreen(List<String> images, int index) {
    Navigator.of(context).push(
      MaterialPageRoute<void>(
        builder: (_) => _FullScreenGallery(images: images, initialIndex: index),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final announcement = widget.announcement;
    final title = announcement['title']?.toString().trim() ?? '';
    final content = announcement['content']?.toString().trim() ?? '';
    final barangayName = announcement['barangayName']?.toString().trim() ?? '';
    final postedBy = announcement['postedBy']?.toString().trim() ?? '';
    final dateText = formatAnnouncementDateTime(announcement['datePosted']);
    final images = announcementImages(announcement);

    return Scaffold(
      backgroundColor: AppColors.background,
      appBar: AppBar(
        backgroundColor: AppColors.background,
        surfaceTintColor: Colors.transparent,
        elevation: 0,
        foregroundColor: AppColors.ink,
        title: const Text(
          'Announcement',
          style: TextStyle(
            fontFamily: appHeadingFontFamily,
            fontWeight: FontWeight.w800,
            fontSize: 18,
            color: AppColors.ink,
          ),
        ),
      ),
      body: SafeArea(
        top: false,
        child: ListView(
          padding: const EdgeInsets.fromLTRB(16, 4, 16, 28),
          children: [
            // ------------------------------------------------
            // PICTURES (swipe; tap to view full screen)
            // ------------------------------------------------
            if (images.isNotEmpty) ...[
              ClipRRect(
                borderRadius: BorderRadius.circular(AppRadius.lg),
                child: AspectRatio(
                  aspectRatio: 4 / 3,
                  child: Stack(
                    children: [
                      PageView.builder(
                        controller: _pageController,
                        itemCount: images.length,
                        onPageChanged: (index) =>
                            setState(() => _currentImage = index),
                        itemBuilder: (context, index) => GestureDetector(
                          onTap: () => _openFullScreen(images, index),
                          child: AnnouncementNetworkImage(url: images[index]),
                        ),
                      ),
                      if (images.length > 1)
                        Positioned(
                          top: 10,
                          right: 10,
                          child: Container(
                            padding: const EdgeInsets.symmetric(
                              horizontal: 10,
                              vertical: 4,
                            ),
                            decoration: BoxDecoration(
                              color: Colors.black54,
                              borderRadius: BorderRadius.circular(20),
                            ),
                            child: Text(
                              '${_currentImage + 1} / ${images.length}',
                              style: const TextStyle(
                                color: Colors.white,
                                fontSize: 12,
                                fontWeight: FontWeight.w700,
                              ),
                            ),
                          ),
                        ),
                    ],
                  ),
                ),
              ),
              if (images.length > 1) ...[
                const SizedBox(height: 10),
                Row(
                  mainAxisAlignment: MainAxisAlignment.center,
                  children: List.generate(images.length, (index) {
                    final active = index == _currentImage;
                    return AnimatedContainer(
                      duration: const Duration(milliseconds: 200),
                      margin: const EdgeInsets.symmetric(horizontal: 3),
                      width: active ? 18 : 7,
                      height: 7,
                      decoration: BoxDecoration(
                        color: active
                            ? AppColors.primary
                            : AppColors.primaryBorder,
                        borderRadius: BorderRadius.circular(4),
                      ),
                    );
                  }),
                ),
              ],
              const SizedBox(height: 16),
            ],

            // ------------------------------------------------
            // TEXT
            // ------------------------------------------------
            Container(
              padding: const EdgeInsets.all(18),
              decoration: BoxDecoration(
                color: Colors.white,
                borderRadius: BorderRadius.circular(AppRadius.lg),
                boxShadow: AppShadows.card,
              ),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  if (barangayName.isNotEmpty)
                    Container(
                      margin: const EdgeInsets.only(bottom: 10),
                      padding: const EdgeInsets.symmetric(
                        horizontal: 10,
                        vertical: 4,
                      ),
                      decoration: BoxDecoration(
                        color: AppColors.primarySoft,
                        borderRadius: BorderRadius.circular(20),
                      ),
                      child: Text(
                        'Barangay $barangayName',
                        style: const TextStyle(
                          fontFamily: appHeadingFontFamily,
                          fontSize: 12,
                          fontWeight: FontWeight.w700,
                          color: AppColors.primary,
                        ),
                      ),
                    ),
                  Text(
                    title.isNotEmpty ? title : 'Announcement',
                    style: const TextStyle(
                      fontFamily: appHeadingFontFamily,
                      fontSize: 20,
                      height: 1.25,
                      fontWeight: FontWeight.w800,
                      color: AppColors.ink,
                    ),
                  ),
                  if (dateText.isNotEmpty) ...[
                    const SizedBox(height: 8),
                    _metaRow(Icons.calendar_month_outlined, dateText),
                  ],
                  if (postedBy.isNotEmpty) ...[
                    const SizedBox(height: 6),
                    _metaRow(
                      Icons.verified_user_outlined,
                      'Posted by $postedBy',
                    ),
                  ],
                  const SizedBox(height: 14),
                  const Divider(height: 1, color: AppColors.divider),
                  const SizedBox(height: 14),
                  SelectableText(
                    content.isNotEmpty
                        ? content
                        : 'No announcement details available.',
                    style: const TextStyle(
                      fontFamily: appFontFamily,
                      fontSize: 14.5,
                      height: 1.6,
                      color: AppColors.ink,
                    ),
                  ),
                ],
              ),
            ),

            // ------------------------------------------------
            // COMMENTS
            // ------------------------------------------------
            const SizedBox(height: 16),
            AnnouncementComments(
              announceID: announcement['announceID']?.toString() ?? '',
              userID: widget.userID,
            ),
          ],
        ),
      ),
    );
  }

  Widget _metaRow(IconData icon, String text) {
    return Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Icon(icon, size: 16, color: AppColors.textSecondary),
        const SizedBox(width: 6),
        Expanded(
          child: Text(
            text,
            style: const TextStyle(
              fontFamily: appFontFamily,
              fontSize: 12.5,
              height: 1.35,
              color: AppColors.textSecondary,
            ),
          ),
        ),
      ],
    );
  }
}

// ============================================================
// FULL-SCREEN PICTURE VIEWER (pinch to zoom, swipe between)
// ============================================================

class _FullScreenGallery extends StatefulWidget {
  final List<String> images;
  final int initialIndex;

  const _FullScreenGallery({required this.images, required this.initialIndex});

  @override
  State<_FullScreenGallery> createState() => _FullScreenGalleryState();
}

class _FullScreenGalleryState extends State<_FullScreenGallery> {
  late final PageController _controller = PageController(
    initialPage: widget.initialIndex,
  );
  late int _index = widget.initialIndex;

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      backgroundColor: Colors.black,
      appBar: AppBar(
        backgroundColor: Colors.black,
        foregroundColor: Colors.white,
        elevation: 0,
        title: widget.images.length > 1
            ? Text(
                '${_index + 1} of ${widget.images.length}',
                style: const TextStyle(fontSize: 16),
              )
            : null,
      ),
      body: PageView.builder(
        controller: _controller,
        itemCount: widget.images.length,
        onPageChanged: (index) => setState(() => _index = index),
        itemBuilder: (context, index) => InteractiveViewer(
          minScale: 1,
          maxScale: 4,
          child: Center(
            child: AnnouncementNetworkImage(
              url: widget.images[index],
              fit: BoxFit.contain,
            ),
          ),
        ),
      ),
    );
  }
}

// ============================================================
// ANNOUNCEMENT COMMENTS
// ------------------------------------------------------------
// Residents and barangay officials comment on an announcement
// (api/announcement_comments.php, same table as the admin
// website). Officials' comments are highlighted with a
// "Barangay" badge. New comments appear automatically.
// ============================================================

class AnnouncementComment {
  const AnnouncementComment({
    required this.id,
    required this.parentID,
    required this.fromBarangay,
    required this.isMine,
    required this.name,
    required this.avatar,
    required this.message,
    required this.hidden,
    required this.replyToName,
    required this.replyToText,
    required this.parentMissing,
    required this.createdAt,
  });

  final int id;

  /// The comment this one replies to (0 = not a reply).
  final int parentID;
  final bool fromBarangay;
  final bool isMine;
  final String name;

  /// Current profile picture of the person who wrote it ('' = none).
  final String avatar;
  final String message;
  final bool hidden;
  final String? replyToName;
  final String? replyToText;

  /// It answered a comment that was removed.
  final bool parentMissing;
  final DateTime? createdAt;

  factory AnnouncementComment.fromJson(Map<String, dynamic> json) =>
      AnnouncementComment(
        id: int.tryParse(json['id']?.toString() ?? '') ?? 0,
        parentID: int.tryParse(json['parentID']?.toString() ?? '') ?? 0,
        fromBarangay: json['fromBarangay'] == true,
        isMine: json['isMine'] == true,
        name: json['name']?.toString() ?? '',
        avatar: json['avatar']?.toString() ?? '',
        message: json['message']?.toString() ?? '',
        hidden: json['hidden'] == true,
        replyToName: json['replyToName']?.toString(),
        replyToText: json['replyToText']?.toString(),
        parentMissing: json['parentMissing'] == true,
        createdAt: parseApiTime(json['createdAt']),
      );
}

/// A comment and the replies that answer it directly (oldest first); each
/// reply carries its own replies, so a reply to a reply hangs under it.
class _CommentNode {
  _CommentNode(this.comment);

  final AnnouncementComment comment;
  final List<_CommentNode> replies = [];
}

class AnnouncementComments extends StatefulWidget {
  final String announceID;
  final String userID;

  const AnnouncementComments({
    super.key,
    required this.announceID,
    required this.userID,
  });

  @override
  State<AnnouncementComments> createState() => _AnnouncementCommentsState();
}

class _AnnouncementCommentsState extends State<AnnouncementComments> {
  static const int _maxLength = 1000;

  /// The "980/1000" counter appears from this many characters on, so
  /// residents see why the box stops accepting text at the limit.
  static const int _counterFrom = 900;

  final TextEditingController _composer = TextEditingController();
  List<AnnouncementComment> _comments = [];
  bool _loading = true;
  bool _posting = false;
  String? _error;
  AnnouncementComment? _replyingTo;
  Timer? _poll;

  /// Comments being deleted right now (their Delete link is disabled).
  final Set<int> _deleting = {};

  @override
  void initState() {
    super.initState();
    _load();
    _poll = Timer.periodic(const Duration(seconds: 15), (_) {
      if (!_posting) _load(silent: true);
    });
    LiveUpdates.instance.changes.addListener(_onLiveUpdate);
    _composer.addListener(() => setState(() {}));
  }

  void _onLiveUpdate() {
    if (mounted && !_posting) _load(silent: true);
  }

  @override
  void dispose() {
    _poll?.cancel();
    LiveUpdates.instance.changes.removeListener(_onLiveUpdate);
    _composer.dispose();
    super.dispose();
  }

  List<AnnouncementComment> _parse(dynamic raw) => raw is List
      ? raw
            .whereType<Map>()
            .map(
              (e) => AnnouncementComment.fromJson(Map<String, dynamic>.from(e)),
            )
            .toList()
      : <AnnouncementComment>[];

  Future<void> _load({bool silent = false}) async {
    if (widget.announceID.isEmpty || widget.userID.isEmpty) {
      setState(() {
        _loading = false;
        _error = 'Comments are not available right now.';
      });
      return;
    }

    if (!silent) {
      setState(() {
        _loading = _comments.isEmpty;
        _error = null;
      });
    }

    final result = await ApiClient.postForm('announcement_comments.php', {
      'action': 'list',
      'userID': widget.userID,
      'announceID': widget.announceID,
    });

    if (!mounted) return;

    if (result.success) {
      setState(() {
        _comments = _parse(result.data);
        _loading = false;
        _error = null;
      });
    } else if (!silent || _comments.isEmpty) {
      setState(() {
        _loading = false;
        _error = result.message;
      });
    }
  }

  Future<void> _post() async {
    final text = _composer.text.trim();
    if (text.isEmpty || _posting) return;

    setState(() => _posting = true);

    final result = await ApiClient.postForm('announcement_comments.php', {
      'action': 'add',
      'userID': widget.userID,
      'announceID': widget.announceID,
      'message': text,
      if (_replyingTo != null) 'parentID': _replyingTo!.id.toString(),
    });

    if (!mounted) return;
    setState(() => _posting = false);

    ScaffoldMessenger.of(context).hideCurrentSnackBar();
    if (result.success) {
      _composer.clear();
      FocusScope.of(context).unfocus();
      setState(() {
        _comments = _parse(result.data);
        _replyingTo = null;
        _error = null;
      });
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(result.message),
          backgroundColor: AppColors.success,
        ),
      );
    } else {
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(result.message),
          backgroundColor: AppColors.danger,
        ),
      );
    }
  }

  /// Deletes one of the resident's own comments, after asking. The server
  /// checks the comment really is theirs.
  Future<void> _delete(AnnouncementComment c) async {
    if (!c.isMine || _deleting.contains(c.id)) return;

    final confirmed = await showDialog<bool>(
      context: context,
      builder: (dialogContext) => AlertDialog(
        title: const Text('Delete comment?'),
        content: const Text(
          'Your comment will be removed from this announcement for everyone.',
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(dialogContext, false),
            child: const Text('Cancel'),
          ),
          TextButton(
            onPressed: () => Navigator.pop(dialogContext, true),
            style: TextButton.styleFrom(foregroundColor: AppColors.danger),
            child: const Text('Delete'),
          ),
        ],
      ),
    );

    if (confirmed != true || !mounted) return;

    setState(() => _deleting.add(c.id));

    final result = await ApiClient.postForm('announcement_comments.php', {
      'action': 'delete',
      'userID': widget.userID,
      'announceID': widget.announceID,
      'commentID': c.id.toString(),
    });

    if (!mounted) return;
    setState(() => _deleting.remove(c.id));

    ScaffoldMessenger.of(context).hideCurrentSnackBar();
    if (result.success) {
      setState(() {
        _comments = _parse(result.data);
        if (_replyingTo?.id == c.id) _replyingTo = null;
        _error = null;
      });
      ScaffoldMessenger.of(
        context,
      ).showSnackBar(const SnackBar(content: Text('Comment deleted.')));
    } else if (result.sessionExpired) {
      return; // ApiClient already logged the user out.
    } else {
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(result.message),
          backgroundColor: AppColors.danger,
        ),
      );
      _load(silent: true);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.all(18),
      decoration: BoxDecoration(
        color: Colors.white,
        borderRadius: BorderRadius.circular(AppRadius.lg),
        boxShadow: AppShadows.card,
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              const Icon(
                Icons.chat_bubble_outline_rounded,
                size: 20,
                color: AppColors.primary,
              ),
              const SizedBox(width: 8),
              Expanded(
                child: Text(
                  _comments.isEmpty
                      ? 'Comments'
                      : 'Comments (${_comments.length})',
                  style: const TextStyle(
                    fontFamily: appHeadingFontFamily,
                    fontSize: 16,
                    fontWeight: FontWeight.w800,
                    color: AppColors.ink,
                  ),
                ),
              ),
            ],
          ),
          const SizedBox(height: 12),
          _buildList(),
          const SizedBox(height: 12),
          _buildComposer(),
        ],
      ),
    );
  }

  Widget _buildList() {
    if (_loading) {
      return const Padding(
        padding: EdgeInsets.symmetric(vertical: 18),
        child: Center(
          child: SizedBox(
            width: 24,
            height: 24,
            child: CircularProgressIndicator(strokeWidth: 2.5),
          ),
        ),
      );
    }

    if (_error != null && _comments.isEmpty) {
      return Column(
        children: [
          Text(
            _error!,
            textAlign: TextAlign.center,
            style: const TextStyle(
              fontFamily: appFontFamily,
              fontSize: 13,
              color: AppColors.textSecondary,
            ),
          ),
          TextButton(onPressed: _load, child: const Text('Try Again')),
        ],
      );
    }

    if (_comments.isEmpty) {
      return const Padding(
        padding: EdgeInsets.symmetric(vertical: 8),
        child: Text(
          'No comments yet. Be the first to ask or share something.',
          style: TextStyle(
            fontFamily: appFontFamily,
            fontSize: 13,
            height: 1.45,
            color: AppColors.textSecondary,
          ),
        ),
      );
    }

    final roots = _commentTree(_comments);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        for (var t = 0; t < roots.length; t++)
          // Each top-level comment is its own thread: the line starts at
          // its picture and ends at its last reply, never reaching the
          // next comment.
          Padding(
            padding: EdgeInsets.only(bottom: t == roots.length - 1 ? 0 : 16),
            child: _commentBranch(roots[t], depth: 0),
          ),
      ],
    );
  }

  /// A comment with its replies under it. Each reply's connector starts at
  /// the picture of the comment it answers, so a reply to a reply hangs
  /// under that reply, not under the top-level comment.
  Widget _commentBranch(_CommentNode node, {required int depth}) {
    final double radius = depth == 0 ? _rootAvatarRadius : _replyAvatarRadius;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        _commentRow(
          node.comment,
          avatarRadius: radius,
          lineBelow: node.replies.isNotEmpty,
        ),
        for (var r = 0; r < node.replies.length; r++)
          _replyRow(
            node.replies[r],
            parentRadius: radius,
            depth: depth + 1,
            isLast: r == node.replies.length - 1,
          ),
      ],
    );
  }

  static const double _rootAvatarRadius = 17;
  static const double _replyAvatarRadius = 14;
  static const double _replyGap = 10;

  /// A comment: picture on the left (with the thread line under it when
  /// it has replies), then the comment and its actions.
  Widget _commentRow(
    AnnouncementComment c, {
    required double avatarRadius,
    bool lineBelow = false,
  }) {
    return IntrinsicHeight(
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          SizedBox(
            width: avatarRadius * 2,
            child: Column(
              children: [
                _avatar(c, radius: avatarRadius),
                if (lineBelow)
                  Expanded(
                    child: Center(
                      child: Container(width: 2, color: _threadLineColor),
                    ),
                  ),
              ],
            ),
          ),
          const SizedBox(width: 10),
          Expanded(
            child: Align(
              alignment: Alignment.topLeft,
              child: _buildComment(
                c,
                isReply: avatarRadius < _rootAvatarRadius,
              ),
            ),
          ),
        ],
      ),
    );
  }

  /// A reply, indented under its comment, with an elbow from the thread
  /// line to the reply's picture. The line continues past it only when
  /// more replies follow.
  Widget _replyRow(
    _CommentNode node, {
    required double parentRadius,
    required int depth,
    required bool isLast,
  }) {
    return IntrinsicHeight(
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          // Under the parent's picture: the line comes down from it.
          SizedBox(
            width: parentRadius * 2,
            child: CustomPaint(
              painter: _ThreadConnectorPainter(
                lineX: parentRadius,
                elbowY: _replyGap + _replyAvatarRadius,
                continues: !isLast,
                color: _threadLineColor,
              ),
            ),
          ),
          Expanded(
            child: Padding(
              padding: const EdgeInsets.only(top: _replyGap),
              child: _commentBranch(node, depth: depth),
            ),
          ),
        ],
      ),
    );
  }

  static const Color _threadLineColor = AppColors.primaryBorder;

  /// Replies are indented at most this many levels, so narrow phones keep
  /// room for the text. A deeper reply is placed at the last level (under
  /// its nearest ancestor there) and still shows "Replying to <name>".
  static const int _maxReplyDepth = 3;

  /// Builds the comment tree: every reply under the comment it answers.
  List<_CommentNode> _commentTree(List<AnnouncementComment> comments) {
    final byID = {for (final c in comments) c.id: c};
    final nodes = {for (final c in comments) c.id: _CommentNode(c)};

    // Levels below the top-level comment (0 = top level). A missing parent
    // (deleted or hidden) makes the comment top level.
    final depthCache = <int, int>{};
    int depthOf(AnnouncementComment c, [int guard = 0]) {
      final cached = depthCache[c.id];
      if (cached != null) return cached;
      final parent = byID[c.parentID];
      final depth = (c.parentID == 0 || parent == null || guard > 100)
          ? 0
          : depthOf(parent, guard + 1) + 1;
      return depthCache[c.id] = depth;
    }

    final roots = <_CommentNode>[];
    for (final c in comments) {
      if (depthOf(c) == 0) {
        roots.add(nodes[c.id]!);
        continue;
      }
      // The comment it answers, or the nearest ancestor that is still
      // shallow enough to take one more level.
      var parent = byID[c.parentID]!;
      while (depthOf(parent) >= _maxReplyDepth) {
        parent = byID[parent.parentID]!;
      }
      nodes[parent.id]!.replies.add(nodes[c.id]!);
    }
    return roots;
  }

  Widget _avatar(AnnouncementComment c, {required double radius}) {
    final bool official = c.fromBarangay;
    final Widget fallback = CircleAvatar(
      radius: radius,
      backgroundColor: official ? AppColors.primary : AppColors.primarySoft,
      child: Icon(
        official ? Icons.account_balance : Icons.person,
        size: radius * (official ? 1.0 : 1.2),
        color: official ? Colors.white : AppColors.primary,
      ),
    );

    if (c.avatar.isEmpty) return fallback;

    return ClipOval(
      child: SizedBox(
        width: radius * 2,
        height: radius * 2,
        child: Image.network(
          c.avatar,
          fit: BoxFit.cover,
          errorBuilder: (context, error, stack) => fallback,
        ),
      ),
    );
  }

  Widget _buildComment(AnnouncementComment c, {required bool isReply}) {
    final bool official = c.fromBarangay;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Container(
          width: double.infinity,
          padding: EdgeInsets.all(isReply ? 10 : 12),
          decoration: BoxDecoration(
            color: official ? AppColors.primarySoft : AppColors.surfaceMuted,
            borderRadius: BorderRadius.circular(AppRadius.md),
            border: Border.all(
              color: official ? AppColors.primaryBorder : Colors.transparent,
            ),
          ),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Wrap(
                crossAxisAlignment: WrapCrossAlignment.center,
                spacing: 6,
                runSpacing: 2,
                children: [
                  Text(
                    c.isMine ? '${c.name} (You)' : c.name,
                    style: TextStyle(
                      fontFamily: appHeadingFontFamily,
                      fontSize: 13,
                      fontWeight: FontWeight.w800,
                      color: official ? AppColors.primary : AppColors.ink,
                    ),
                  ),
                  if (official) _badge('Barangay', AppColors.primary),
                  if (c.hidden) _badge('Hidden by barangay', AppColors.danger),
                ],
              ),
              if (c.replyToName != null)
                _replyPreview(c.replyToName!, c.replyToText ?? ''),
              if (c.parentMissing)
                const Padding(
                  padding: EdgeInsets.only(top: 2),
                  child: Text(
                    'Replying to a comment that was removed',
                    style: TextStyle(
                      fontFamily: appFontFamily,
                      fontSize: 11.5,
                      fontStyle: FontStyle.italic,
                      color: AppColors.textMuted,
                    ),
                  ),
                ),
              const SizedBox(height: 4),
              Text(
                c.message,
                style: const TextStyle(
                  fontFamily: appFontFamily,
                  fontFamilyFallback: emojiFontFallback,
                  fontSize: 13.5,
                  height: 1.45,
                  color: AppColors.ink,
                ),
              ),
            ],
          ),
        ),
        Padding(
          padding: const EdgeInsets.fromLTRB(4, 4, 4, 0),
          // Wraps onto a second line when a narrow reply has no room for
          // the time, Reply and Delete side by side.
          child: Wrap(
            spacing: 12,
            runSpacing: 2,
            crossAxisAlignment: WrapCrossAlignment.center,
            children: [
              Text(
                relativeTime(c.createdAt),
                style: const TextStyle(
                  fontFamily: appFontFamily,
                  fontSize: 11.5,
                  color: AppColors.textMuted,
                ),
              ),
              if (!c.hidden) ...[
                InkWell(
                  onTap: () => setState(() => _replyingTo = c),
                  child: const Padding(
                    padding: EdgeInsets.symmetric(vertical: 2),
                    child: Text(
                      'Reply',
                      style: TextStyle(
                        fontFamily: appHeadingFontFamily,
                        fontSize: 11.5,
                        fontWeight: FontWeight.w700,
                        color: AppColors.primary,
                      ),
                    ),
                  ),
                ),
              ],
              // Only on the resident's own comments.
              if (c.isMine) ...[
                InkWell(
                  onTap: _deleting.contains(c.id) ? null : () => _delete(c),
                  child: Padding(
                    padding: const EdgeInsets.symmetric(vertical: 2),
                    child: Text(
                      'Delete',
                      style: TextStyle(
                        fontFamily: appHeadingFontFamily,
                        fontSize: 11.5,
                        fontWeight: FontWeight.w700,
                        color: _deleting.contains(c.id)
                            ? AppColors.textMuted
                            : AppColors.danger,
                      ),
                    ),
                  ),
                ),
              ],
            ],
          ),
        ),
      ],
    );
  }

  /// "↪ Replying to Name" and the first words of that comment.
  Widget _replyPreview(String name, String text) {
    return Container(
      margin: const EdgeInsets.only(top: 4),
      padding: const EdgeInsets.fromLTRB(8, 4, 8, 5),
      decoration: BoxDecoration(
        color: Colors.white.withValues(alpha: 0.7),
        borderRadius: BorderRadius.circular(8),
        border: const Border(
          left: BorderSide(color: AppColors.primary, width: 3),
        ),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              const Icon(
                Icons.subdirectory_arrow_right_rounded,
                size: 13,
                color: AppColors.primary,
              ),
              const SizedBox(width: 3),
              Flexible(
                child: Text(
                  'Replying to $name',
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: const TextStyle(
                    fontFamily: appHeadingFontFamily,
                    fontSize: 11.5,
                    fontWeight: FontWeight.w800,
                    color: AppColors.primary,
                  ),
                ),
              ),
            ],
          ),
          if (text.isNotEmpty)
            Text(
              text,
              maxLines: 2,
              overflow: TextOverflow.ellipsis,
              style: const TextStyle(
                fontFamily: appFontFamily,
                fontFamilyFallback: emojiFontFallback,
                fontSize: 11.5,
                color: AppColors.textSecondary,
              ),
            ),
        ],
      ),
    );
  }

  Widget _badge(String label, Color color) {
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 7, vertical: 2),
      decoration: BoxDecoration(
        color: color.withValues(alpha: 0.12),
        borderRadius: BorderRadius.circular(10),
      ),
      child: Text(
        label,
        style: TextStyle(
          fontFamily: appHeadingFontFamily,
          fontSize: 10.5,
          fontWeight: FontWeight.w800,
          color: color,
        ),
      ),
    );
  }

  Widget _buildComposer() {
    final bool canPost = _composer.text.trim().isNotEmpty && !_posting;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        if (_replyingTo != null)
          Padding(
            padding: const EdgeInsets.only(bottom: 6),
            child: Row(
              children: [
                Expanded(
                  child: _replyPreview(_replyingTo!.name, _replyingTo!.message),
                ),
                InkWell(
                  onTap: () => setState(() => _replyingTo = null),
                  child: const Padding(
                    padding: EdgeInsets.all(4),
                    child: Icon(
                      Icons.close_rounded,
                      size: 16,
                      color: AppColors.textSecondary,
                    ),
                  ),
                ),
              ],
            ),
          ),
        Row(
          crossAxisAlignment: CrossAxisAlignment.end,
          children: [
            Expanded(
              child: TextField(
                controller: _composer,
                minLines: 1,
                maxLines: 4,
                maxLength: _maxLength,
                textCapitalization: TextCapitalization.sentences,
                style: const TextStyle(
                  fontFamily: appFontFamily,
                  fontFamilyFallback: emojiFontFallback,
                  fontSize: 14,
                ),
                decoration: InputDecoration(
                  hintText: _replyingTo != null
                      ? 'Write a reply…'
                      : 'Write a comment…',
                  // Counted like the box's own limit (by characters).
                  counterText: _composer.text.characters.length >= _counterFrom
                      ? '${_composer.text.characters.length}/$_maxLength'
                      : '',
                  counterStyle: TextStyle(
                    fontFamily: appFontFamily,
                    fontSize: 11.5,
                    fontWeight: FontWeight.w600,
                    color: _composer.text.characters.length >= _maxLength
                        ? AppColors.danger
                        : AppColors.textMuted,
                  ),
                  isDense: true,
                ),
              ),
            ),
            const SizedBox(width: 6),
            IconButton.filled(
              tooltip: 'Post comment',
              onPressed: canPost ? _post : null,
              style: IconButton.styleFrom(
                backgroundColor: AppColors.primary,
                disabledBackgroundColor: AppColors.disabled,
              ),
              icon: _posting
                  ? const SizedBox(
                      width: 18,
                      height: 18,
                      child: CircularProgressIndicator(
                        strokeWidth: 2.2,
                        color: Colors.white,
                      ),
                    )
                  : const Icon(Icons.send_rounded, color: Colors.white),
            ),
          ],
        ),
      ],
    );
  }
}

/// The thread line beside a reply: down from the comment's picture, then
/// a rounded elbow into the reply's picture. When more replies follow,
/// the line also continues down to them.
class _ThreadConnectorPainter extends CustomPainter {
  const _ThreadConnectorPainter({
    required this.lineX,
    required this.elbowY,
    required this.continues,
    required this.color,
  });

  final double lineX;
  final double elbowY;
  final bool continues;
  final Color color;

  @override
  void paint(Canvas canvas, Size size) {
    const double bend = 8;
    final paint = Paint()
      ..color = color
      ..strokeWidth = 2
      ..style = PaintingStyle.stroke
      ..strokeCap = StrokeCap.round;

    final elbow = Path()
      ..moveTo(lineX, 0)
      ..lineTo(lineX, elbowY - bend)
      ..quadraticBezierTo(lineX, elbowY, lineX + bend, elbowY)
      ..lineTo(size.width, elbowY);
    canvas.drawPath(elbow, paint);

    if (continues) {
      canvas.drawLine(
        Offset(lineX, elbowY - bend),
        Offset(lineX, size.height),
        paint,
      );
    }
  }

  @override
  bool shouldRepaint(_ThreadConnectorPainter old) =>
      old.lineX != lineX ||
      old.elbowY != elbowY ||
      old.continues != continues ||
      old.color != color;
}
