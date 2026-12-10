part of 'leaderboard_page.dart';

// ============================================================
// REWARDS (third tab of the Leaderboard page)
// ------------------------------------------------------------
// Rewards the barangay added on the admin website, what the
// resident can redeem, and the rewards they already claimed.
// The data comes with get_leaderboard.php (so it refreshes with
// the page's live updates); claims go to redeem_reward.php,
// which checks points and stock again on the server. The
// button's state here only decides how it looks.
// ============================================================

/// The resident's points for rewards and the rewards of their barangay.
class RewardsData {
  const RewardsData({
    this.earned = 0,
    this.spent = 0,
    this.available = 0,
    this.rewards = const [],
    this.claims = const [],
  });

  /// Same total as the leaderboard (never goes down when claiming).
  final int earned;

  /// Points used on rewards.
  final int spent;

  /// Points the resident can still use (earned - spent).
  final int available;

  final List<RewardItem> rewards;
  final List<RewardClaim> claims;

  /// Rewards the resident has enough points for right now.
  List<RewardItem> get redeemable =>
      rewards.where((r) => r.canRedeem).toList(growable: false);

  factory RewardsData.fromJson(Object? json) {
    if (json is! Map) return const RewardsData();
    final balance = json['balance'] is Map ? json['balance'] as Map : const {};
    int number(Object? v) => int.tryParse(v?.toString() ?? '') ?? 0;
    return RewardsData(
      earned: number(balance['earned']),
      spent: number(balance['spent']),
      available: number(balance['available']),
      rewards: (json['rewards'] is List ? json['rewards'] as List : const [])
          .whereType<Map>()
          .map(RewardItem.fromJson)
          .toList(),
      claims: (json['claims'] is List ? json['claims'] as List : const [])
          .whereType<Map>()
          .map(RewardClaim.fromJson)
          .toList(),
    );
  }
}

class RewardItem {
  const RewardItem({
    required this.rewardID,
    required this.name,
    required this.description,
    required this.imagePath,
    required this.pointsRequired,
    required this.quantity,
    required this.status,
    required this.pointsShort,
  });

  final int rewardID;
  final String name;
  final String description;
  final String imagePath;
  final int pointsRequired;

  /// How many are left.
  final int quantity;

  /// "redeemable", "need_points", "claimed" or "out_of_stock".
  final String status;

  /// Points still missing (0 when the resident has enough).
  final int pointsShort;

  bool get isAvailable => quantity > 0;
  bool get canRedeem => status == 'redeemable' && isAvailable;

  factory RewardItem.fromJson(Map json) {
    int number(Object? v) => int.tryParse(v?.toString() ?? '') ?? 0;
    return RewardItem(
      rewardID: number(json['rewardID']),
      name: json['name']?.toString().trim() ?? '',
      description: json['description']?.toString().trim() ?? '',
      imagePath: json['imagePath']?.toString().trim() ?? '',
      pointsRequired: number(json['pointsRequired']),
      quantity: number(json['quantity']),
      status: json['status']?.toString() ?? '',
      pointsShort: number(json['pointsShort']),
    );
  }
}

class RewardClaim {
  const RewardClaim({
    required this.redemptionID,
    required this.rewardName,
    required this.pointsSpent,
    required this.date,
  });

  final int redemptionID;
  final String rewardName;
  final int pointsSpent;
  final DateTime? date;

  factory RewardClaim.fromJson(Map json) => RewardClaim(
    redemptionID: int.tryParse(json['redemptionID']?.toString() ?? '') ?? 0,
    rewardName: json['rewardName']?.toString().trim() ?? '',
    pointsSpent: int.tryParse(json['pointsSpent']?.toString() ?? '') ?? 0,
    date: parseApiTime(json['date']),
  );
}

/// "#00012": the number the resident shows when receiving the reward
/// (the admin website's Claims History shows the same).
String rewardClaimNumber(int redemptionID) =>
    '#${redemptionID.toString().padLeft(5, '0')}';

String _pointsWord(int n) => n == 1 ? '1 point' : '$n points';

/// "Umbrella", "Umbrella and Eco Bag", "Umbrella, Eco Bag and Rice".
String _nameList(List<String> names) {
  if (names.length <= 1) return names.join();
  return '${names.sublist(0, names.length - 1).join(', ')} and ${names.last}';
}

// ------------------------------------------------------------
// "You can redeem a reward" — shown on the Your points card and
// at the top of the Rewards tab while the resident has enough
// points for at least one reward.
// ------------------------------------------------------------

class _RewardsReadyBanner extends StatelessWidget {
  const _RewardsReadyBanner({required this.rewards, this.onTap});

  final List<RewardItem> rewards;

  /// Opens the Rewards tab (null when already there).
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) {
    final names = rewards.map((r) => r.name).toList();
    final title = rewards.length == 1
        ? 'You have enough points for a reward!'
        : 'You have enough points for ${rewards.length} rewards!';
    final content = Padding(
      padding: const EdgeInsets.fromLTRB(14, 12, 12, 12),
      child: Row(
        children: [
          const CircleAvatar(
            radius: 18,
            backgroundColor: Colors.white,
            child: Icon(
              Icons.card_giftcard_rounded,
              color: AppColors.success,
              size: 20,
            ),
          ),
          const SizedBox(width: 12),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  title,
                  style: const TextStyle(
                    fontFamily: appHeadingFontFamily,
                    fontSize: 14,
                    fontWeight: FontWeight.w800,
                    color: AppColors.ink,
                  ),
                ),
                const SizedBox(height: 2),
                Text(
                  'You can redeem ${_nameList(names)}.',
                  style: const TextStyle(
                    fontFamily: appFontFamily,
                    fontSize: 12.5,
                    height: 1.35,
                    color: AppColors.textSecondary,
                  ),
                ),
              ],
            ),
          ),
          if (onTap != null) ...[
            const SizedBox(width: 6),
            const Icon(Icons.chevron_right_rounded, color: AppColors.success),
          ],
        ],
      ),
    );

    return Semantics(
      button: onTap != null,
      child: Material(
        color: AppColors.successSoft,
        borderRadius: BorderRadius.circular(AppRadius.md),
        clipBehavior: Clip.antiAlias,
        child: onTap == null ? content : InkWell(onTap: onTap, child: content),
      ),
    );
  }
}

// ------------------------------------------------------------
// Points the resident can use.
// ------------------------------------------------------------

class _RewardsBalanceCard extends StatelessWidget {
  const _RewardsBalanceCard({required this.data});

  final RewardsData data;

  static const _labelStyle = TextStyle(
    fontFamily: appFontFamily,
    fontSize: 13,
    color: AppColors.textSecondary,
  );
  static const _valueStyle = TextStyle(
    fontFamily: appHeadingFontFamily,
    fontSize: 26,
    height: 1.15,
    fontWeight: FontWeight.w900,
    color: AppColors.ink,
  );

  @override
  Widget build(BuildContext context) {
    final usable = data.available < 0 ? 0 : data.available;
    final scaler = MediaQuery.textScalerOf(context);
    double widthOf(String text, TextStyle style) => (TextPainter(
      text: TextSpan(text: text, style: style),
      textDirection: TextDirection.ltr,
      textScaler: scaler,
      maxLines: 1,
    )..layout()).width;

    final notes = Column(
      crossAxisAlignment: CrossAxisAlignment.end,
      children: [
        _BalanceNote(value: data.earned, label: 'earned'),
        const SizedBox(height: 4),
        _BalanceNote(value: data.spent, label: 'used'),
      ],
    );

    return Container(
      padding: const EdgeInsets.all(16),
      decoration: BoxDecoration(
        color: AppColors.surface,
        borderRadius: BorderRadius.circular(AppRadius.lg),
        border: Border.all(color: AppColors.border),
      ),
      child: LayoutBuilder(
        builder: (context, constraints) {
          // Side by side when everything fits on one line each; on a
          // small phone or with large text, "earned · used" goes below.
          final left = math.max(
            widthOf('Available points', _labelStyle),
            widthOf('$usable', _valueStyle),
          );
          final right = math.max(
            widthOf('${data.earned} earned', _BalanceNote.style),
            widthOf('${data.spent} used', _BalanceNote.style),
          );
          final sideBySide =
              48 + 14 + left + 12 + right <= constraints.maxWidth;

          return Row(
            children: [
              const CircleAvatar(
                radius: 24,
                backgroundColor: AppColors.warningSoft,
                child: Icon(
                  Icons.redeem_rounded,
                  color: AppColors.warning,
                  size: 24,
                ),
              ),
              const SizedBox(width: 14),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const Text(
                      'Available points',
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      style: _labelStyle,
                    ),
                    FittedBox(
                      fit: BoxFit.scaleDown,
                      alignment: Alignment.centerLeft,
                      child: Text('$usable', style: _valueStyle),
                    ),
                    if (!sideBySide) ...[
                      const SizedBox(height: 2),
                      FittedBox(
                        fit: BoxFit.scaleDown,
                        alignment: Alignment.centerLeft,
                        child: Row(
                          mainAxisSize: MainAxisSize.min,
                          children: [
                            _BalanceNote(value: data.earned, label: 'earned'),
                            const Text(
                              '  ·  ',
                              style: TextStyle(color: AppColors.textMuted),
                            ),
                            _BalanceNote(value: data.spent, label: 'used'),
                          ],
                        ),
                      ),
                    ],
                  ],
                ),
              ),
              if (sideBySide) ...[const SizedBox(width: 12), notes],
            ],
          );
        },
      ),
    );
  }
}

/// "6 earned" / "0 used" beside the available points.
class _BalanceNote extends StatelessWidget {
  const _BalanceNote({required this.value, required this.label});

  final int value;
  final String label;

  static const style = TextStyle(
    fontFamily: appFontFamily,
    fontSize: 12.5,
    fontWeight: FontWeight.w600,
    color: AppColors.textSecondary,
  );

  @override
  Widget build(BuildContext context) {
    return Text.rich(
      TextSpan(
        children: [
          TextSpan(
            text: '$value ',
            style: const TextStyle(
              fontWeight: FontWeight.w800,
              color: AppColors.ink,
            ),
          ),
          TextSpan(text: label),
        ],
      ),
      maxLines: 1,
      style: style,
    );
  }
}

// ------------------------------------------------------------
// One reward: photo, name, description, points, how many are
// left, and the Redeem button.
// ------------------------------------------------------------

class _RewardCard extends StatelessWidget {
  const _RewardCard({
    required this.reward,
    required this.busy,
    required this.onRedeem,
  });

  final RewardItem reward;

  /// This reward's claim is being sent.
  final bool busy;

  /// Null while another claim is being sent.
  final VoidCallback? onRedeem;

  @override
  Widget build(BuildContext context) {
    final url = profileImageUrl(reward.imagePath);
    final available = reward.isAvailable;

    return Container(
      clipBehavior: Clip.antiAlias,
      decoration: BoxDecoration(
        color: AppColors.surface,
        borderRadius: BorderRadius.circular(AppRadius.lg),
        border: Border.all(color: AppColors.border),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          AspectRatio(
            aspectRatio: 16 / 9,
            child: Stack(
              fit: StackFit.expand,
              children: [
                ColorFiltered(
                  // Out of stock: the photo is shown greyed out.
                  colorFilter: available
                      ? const ColorFilter.mode(
                          Colors.transparent,
                          BlendMode.dst,
                        )
                      : const ColorFilter.matrix(<double>[
                          0.33, 0.33, 0.33, 0, 40, //
                          0.33, 0.33, 0.33, 0, 40, //
                          0.33, 0.33, 0.33, 0, 40, //
                          0, 0, 0, 1, 0, //
                        ]),
                  child: url == null
                      ? const _RewardPhotoPlaceholder()
                      : Image.network(
                          url,
                          fit: BoxFit.cover,
                          errorBuilder: (_, _, _) =>
                              const _RewardPhotoPlaceholder(),
                          loadingBuilder: (context, child, progress) =>
                              progress == null
                              ? child
                              : const _RewardPhotoPlaceholder(),
                        ),
                ),
                Positioned(
                  left: 12,
                  bottom: 12,
                  child: Container(
                    padding: const EdgeInsets.symmetric(
                      horizontal: 11,
                      vertical: 5,
                    ),
                    decoration: BoxDecoration(
                      color: Colors.white.withValues(alpha: 0.95),
                      borderRadius: BorderRadius.circular(999),
                    ),
                    child: Row(
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        const Icon(
                          Icons.star_rounded,
                          size: 16,
                          color: Color(0xFFD4A017),
                        ),
                        const SizedBox(width: 4),
                        Text(
                          _pointsWord(reward.pointsRequired),
                          style: const TextStyle(
                            fontFamily: appHeadingFontFamily,
                            fontSize: 13,
                            fontWeight: FontWeight.w800,
                            color: AppColors.ink,
                          ),
                        ),
                      ],
                    ),
                  ),
                ),
              ],
            ),
          ),
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 14, 16, 16),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Row(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Expanded(
                      child: Text(
                        reward.name,
                        style: const TextStyle(
                          fontFamily: appHeadingFontFamily,
                          fontSize: 16.5,
                          fontWeight: FontWeight.w800,
                          color: AppColors.ink,
                        ),
                      ),
                    ),
                    const SizedBox(width: 10),
                    _ValueChip(
                      text: available
                          ? '${reward.quantity} left'
                          : 'Out of stock',
                      color: available ? AppColors.success : AppColors.danger,
                      background: available
                          ? AppColors.successSoft
                          : AppColors.dangerSoft,
                    ),
                  ],
                ),
                if (reward.description.isNotEmpty) ...[
                  const SizedBox(height: 6),
                  Text(
                    reward.description,
                    maxLines: 4,
                    overflow: TextOverflow.ellipsis,
                    style: const TextStyle(
                      fontFamily: appFontFamily,
                      fontSize: 13.5,
                      height: 1.45,
                      color: AppColors.textSecondary,
                    ),
                  ),
                ],
                const SizedBox(height: 14),
                _RedeemButton(reward: reward, busy: busy, onPressed: onRedeem),
              ],
            ),
          ),
        ],
      ),
    );
  }
}

class _RewardPhotoPlaceholder extends StatelessWidget {
  const _RewardPhotoPlaceholder();

  @override
  Widget build(BuildContext context) {
    return const ColoredBox(
      color: AppColors.primarySoft,
      child: Center(
        child: Icon(
          Icons.card_giftcard_rounded,
          size: 48,
          color: AppColors.primary,
        ),
      ),
    );
  }
}

/// Redeem (only when the resident has enough points and some are left),
/// otherwise a disabled button that says why.
class _RedeemButton extends StatelessWidget {
  const _RedeemButton({
    required this.reward,
    required this.busy,
    required this.onPressed,
  });

  final RewardItem reward;
  final bool busy;
  final VoidCallback? onPressed;

  @override
  Widget build(BuildContext context) {
    final (IconData icon, String label) = switch (reward.status) {
      'claimed' => (Icons.check_circle_rounded, 'Claimed'),
      'out_of_stock' => (Icons.remove_shopping_cart_rounded, 'Out of stock'),
      'need_points' => (
        Icons.lock_rounded,
        'Need ${_pointsWord(reward.pointsShort)} more',
      ),
      _ => (Icons.redeem_rounded, 'Redeem'),
    };
    final enabled = reward.canRedeem && onPressed != null && !busy;
    final claimed = reward.status == 'claimed';

    return SizedBox(
      height: 46,
      child: FilledButton.icon(
        onPressed: enabled ? onPressed : null,
        icon: busy
            ? const SizedBox(
                width: 18,
                height: 18,
                child: CircularProgressIndicator(
                  strokeWidth: 2.2,
                  color: Colors.white,
                ),
              )
            : Icon(icon, size: 19),
        // Shrinks a little on small phones instead of cutting the words.
        label: FittedBox(
          fit: BoxFit.scaleDown,
          child: Text(busy ? 'Redeeming…' : label, maxLines: 1),
        ),
        style: FilledButton.styleFrom(
          backgroundColor: AppColors.primary,
          foregroundColor: Colors.white,
          disabledBackgroundColor: busy
              ? AppColors.primary
              : claimed
              ? AppColors.successSoft
              : AppColors.surfaceMuted,
          disabledForegroundColor: busy
              ? Colors.white
              : claimed
              ? AppColors.success
              : AppColors.textSecondary,
          shape: RoundedRectangleBorder(
            borderRadius: BorderRadius.circular(AppRadius.sm),
          ),
          textStyle: const TextStyle(
            fontFamily: appHeadingFontFamily,
            fontSize: 14.5,
            fontWeight: FontWeight.w800,
          ),
        ),
      ),
    );
  }
}

// ------------------------------------------------------------
// One claimed reward ("Your claimed rewards").
// ------------------------------------------------------------

class _ClaimRow extends StatelessWidget {
  const _ClaimRow({required this.claim});

  final RewardClaim claim;

  @override
  Widget build(BuildContext context) {
    final date = claim.date == null ? '' : relativeTime(claim.date);
    return Padding(
      padding: const EdgeInsets.fromLTRB(16, 13, 16, 13),
      child: Row(
        children: [
          const CircleAvatar(
            radius: 19,
            backgroundColor: AppColors.successSoft,
            child: Icon(
              Icons.check_rounded,
              color: AppColors.success,
              size: 20,
            ),
          ),
          const SizedBox(width: 14),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  claim.rewardName,
                  maxLines: 2,
                  overflow: TextOverflow.ellipsis,
                  style: const TextStyle(
                    fontFamily: appHeadingFontFamily,
                    fontSize: 15,
                    fontWeight: FontWeight.w700,
                    color: AppColors.ink,
                  ),
                ),
                const SizedBox(height: 3),
                Text(
                  date.isEmpty
                      ? 'Claim ${rewardClaimNumber(claim.redemptionID)}'
                      : 'Claim ${rewardClaimNumber(claim.redemptionID)} · $date',
                  style: const TextStyle(
                    fontFamily: appFontFamily,
                    fontSize: 12.5,
                    color: AppColors.textMuted,
                  ),
                ),
              ],
            ),
          ),
          const SizedBox(width: 10),
          Text(
            '−${claim.pointsSpent}',
            style: const TextStyle(
              fontFamily: appHeadingFontFamily,
              fontSize: 14.5,
              fontWeight: FontWeight.w800,
              color: AppColors.textSecondary,
            ),
          ),
        ],
      ),
    );
  }
}
