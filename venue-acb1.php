<?php
// venue-screen.php - Responsive Banner, Dynamic Sponsor Banner/Logos & Venue Console
if (file_exists(__DIR__ . '/config.php')) {
    require_once __DIR__ . '/config.php';
} elseif (file_exists(__DIR__ . '/../config.php')) {
    require_once __DIR__ . '/../config.php';
}

if (file_exists(__DIR__ . '/ComputeEngine.php')) {
    require_once __DIR__ . '/ComputeEngine.php';
} elseif (file_exists(__DIR__ . '/../ComputeEngine.php')) {
    require_once __DIR__ . '/../ComputeEngine.php';
}

if (session_status() === PHP_SESSION_NONE) session_start();

global $pdo; 
if (!$pdo) {
    die("Database Connection Failed: Master PDO connection object is missing.");
}

// Keep building details and last-season history on separate display lines.
function formatVenueDescription($description) {
    $text = trim((string)$description);
    $text = preg_replace('/\s*\|\s*/u', "\n", $text);
    $text = preg_replace('/[^\S\r\n]+(?=Last\s+Season\b)/iu', "\n", $text);
    return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
}

// ROOT-RELATIVE UPLOADS PREPENDER
function prependUploads($path, $default = 'player.jpg') {
    $path = trim((string)$path);
    if ($path === '') return $default ? '/uploads/' . ltrim($default, '/') : '';
    if (strpos($path, 'http://') === 0 || strpos($path, 'https://') === 0) return $path;
    $clean = ltrim($path, '/');
    if (strpos($clean, 'uploads/') === 0) return '/' . $clean;
    return '/uploads/' . $clean;
}

if (!function_exists('moneyFormatIndia')) {
    function moneyFormatIndia($num) {
        if ($num === null || $num === '') return '0';
        $num = (float)$num;
        $is_negative = $num < 0;
        $abs = abs($num);
        if ($abs >= 10000000) $formatted = round($abs / 10000000, 2) . ' cr';
        elseif ($abs >= 100000) $formatted = round($abs / 100000, 2) . ' lac';
        elseif ($abs >= 1000) $formatted = round($abs / 1000, 2) . ' k';
        else $formatted = (string)$abs;
        return ($is_negative ? '-' : '') . $formatted;
    }
}

// UTF-8 Sanitizer Helper for Safe JSON Encoding
function utf8ize($mixed) {
    if (is_array($mixed)) {
        foreach ($mixed as $key => $value) {
            $mixed[$key] = utf8ize($value);
        }
    } elseif (is_string($mixed)) {
        return mb_convert_encoding($mixed, 'UTF-8', 'UTF-8');
    }
    return $mixed;
}

// Determine Active Auction ID
$auction_id = isset($_GET['auction_id']) ? (int)$_GET['auction_id'] : (isset($_POST['auction_id']) ? (int)$_POST['auction_id'] : 0);

if ($auction_id === 0) {
    $latest_stmt = $pdo->query("SELECT id FROM auctions ORDER BY id DESC LIMIT 1");
    $auction_id = (int)$latest_stmt->fetchColumn();
}

if ($auction_id === 0) {
    die("Error: No active auction tournament context found in the database.");
}

// Ensure Live Auction State Row Exists
$check_state = $pdo->prepare("SELECT * FROM live_auction_state WHERE active_auction_id = ?");
$check_state->execute([$auction_id]);
if (!$check_state->fetch(PDO::FETCH_ASSOC)) {
    $pdo->prepare("INSERT INTO live_auction_state (active_auction_id, current_player_id, current_highest_bid, current_highest_bidder_team_id) VALUES (?, NULL, 0, NULL)")->execute([$auction_id]);
}

// Dynamic check for updated_at column in players table
$has_updated_at = false;
try {
    $col_check = $pdo->query("SHOW COLUMNS FROM players LIKE 'updated_at'");
    $has_updated_at = (bool)$col_check->fetch();
} catch (Exception $e) {
    $has_updated_at = false;
}

$team_order_clause    = $has_updated_at ? "ORDER BY updated_at ASC, id ASC" : "ORDER BY id ASC";
$updates_order_clause = $has_updated_at ? "ORDER BY p.updated_at DESC, p.id DESC" : "ORDER BY p.id DESC";
$last_sold_clause     = $has_updated_at ? "ORDER BY p.updated_at DESC, p.id DESC" : "ORDER BY p.id DESC";

// EXACT INDEX.PHP LOGIC: RESOLVE COMPLETE LIVE AUCTION STATE
function getResolvedLiveAuctionState($pdo, $auction_id, $last_sold_clause = "ORDER BY p.id DESC") {
    $state_q = $pdo->prepare("
        SELECT 
            s.*,
            a.auction_name,
            a.auction_logo,
            a.sponsor_banner,
            a.sponsor_logos,
            a.total_budget,
            a.max_players_per_team,
            a.banner_color,
            a.bg_img,
            a.theme_panel_color,
            a.theme_card_color,
            a.theme_row_color,
            a.theme_border_color
        FROM live_auction_state s 
        JOIN auctions a ON s.active_auction_id = a.id
        WHERE s.active_auction_id = ?
        ORDER BY s.id DESC LIMIT 1
    ");
    $state_q->execute([$auction_id]);
    $live_state = $state_q->fetch(PDO::FETCH_ASSOC);

    if (!$live_state) return null;

    $player_id = $live_state['current_player_id'] ?? null;
    $player_data = null;

    if (!empty($player_id)) {
        $p_stmt = $pdo->prepare("
            SELECT 
                p.id as player_id, p.player_name, p.category, p.base_price, p.bid_increment, 
                p.current_price, p.pic, p.age, p.gender, p.skills, p.skills_2 as skills2, 
                p.description, p.notes, p.status as player_status, p.team_id
            FROM players p
            WHERE p.id = ? AND p.auction_id = ?
        ");
        $p_stmt->execute([$player_id, $auction_id]);
        $player_data = $p_stmt->fetch(PDO::FETCH_ASSOC);
    }

    // FALLBACK: If current_player_id is NULL, fetch the last processed SOLD or UNSOLD player
    if (!$player_data) {
        $last_p_stmt = $pdo->prepare("
            SELECT 
                p.id as player_id, p.player_name, p.category, p.base_price, p.bid_increment, 
                p.current_price, p.pic, p.age, p.gender, p.skills, p.skills_2 as skills2, 
                p.description, p.notes, p.status as player_status, p.team_id
            FROM players p
            WHERE p.auction_id = ? AND (LOWER(TRIM(p.status)) = 'sold' OR LOWER(TRIM(p.status)) = 'unsold')
            {$last_sold_clause}
            LIMIT 1
        ");
        $last_p_stmt->execute([$auction_id]);
        $player_data = $last_p_stmt->fetch(PDO::FETCH_ASSOC);
    }

    if ($player_data) {
        $live_state['current_player_id'] = $player_data['player_id'];
        $live_state['player_name'] = $player_data['player_name'];
        $live_state['category'] = $player_data['category'];
        $live_state['base_price'] = $player_data['base_price'];
        $live_state['pic'] = $player_data['pic'];
        $live_state['age'] = $player_data['age'];
        $live_state['gender'] = $player_data['gender'];
        $live_state['skills'] = $player_data['skills'];
        $live_state['skills2'] = $player_data['skills2'];
        $live_state['description'] = $player_data['description'];
        $live_state['notes'] = $player_data['notes'];
        $live_state['player_status'] = strtolower(trim($player_data['player_status'] ?? ''));

        if ($live_state['player_status'] === 'sold') {
            $live_state['current_highest_bid'] = $player_data['current_price'] > 0 ? $player_data['current_price'] : $player_data['base_price'];
        } elseif ($live_state['player_status'] === 'unsold') {
            $live_state['current_highest_bid'] = $player_data['base_price'];
            $live_state['current_highest_bidder_team_id'] = null;
            $live_state['highest_bidder_name'] = 'UNSOLD';
            $live_state['highest_bidder_logo'] = null;
        } else {
            if ((float)($live_state['current_highest_bid'] ?? 0) == 0) {
                $live_state['current_highest_bid'] = $player_data['base_price'];
            }
        }

        if ($live_state['player_status'] !== 'unsold') {
            $team_id = !empty($player_data['team_id']) 
                ? $player_data['team_id'] 
                : (!empty($live_state['current_highest_bidder_team_id']) ? $live_state['current_highest_bidder_team_id'] : null);
                
            if (!empty($team_id)) {
                $t_fetch = $pdo->prepare("SELECT id, team_name, team_logo FROM teams WHERE id = ?");
                $t_fetch->execute([$team_id]);
                $t_info = $t_fetch->fetch(PDO::FETCH_ASSOC);
                if ($t_info) {
                    $live_state['current_highest_bidder_team_id'] = $t_info['id'];
                    $live_state['highest_bidder_name'] = $t_info['team_name'];
                    $live_state['highest_bidder_logo'] = $t_info['team_logo'];
                }
            }
        }
    } else {
        $live_state['current_player_id'] = null;
        $live_state['player_name'] = null;
    }

    $live_state['auction_logo'] = prependUploads($live_state['auction_logo'] ?? '', 'Bombay Gymkhana Logo.png');
    $live_state['pic'] = prependUploads($live_state['pic'] ?? '', 'player.jpg');
    $live_state['sponsor_banner'] = !empty($live_state['sponsor_banner']) ? prependUploads($live_state['sponsor_banner'], '') : '';

    $logos_raw = $live_state['sponsor_logos'] ?? '';
    $processed_logos = [];
    if (!empty($logos_raw)) {
        $decoded = json_decode($logos_raw, true);
        $arr = is_array($decoded) ? $decoded : explode(',', $logos_raw);
        foreach ($arr as $lg) {
            if (trim($lg) !== '') {
                $processed_logos[] = prependUploads(trim($lg), '');
            }
        }
    }
    $live_state['sponsor_logos_list'] = $processed_logos;

    if (empty($live_state['highest_bidder_logo'])) {
        $live_state['highest_bidder_logo'] = $live_state['auction_logo'];
    } else {
        $live_state['highest_bidder_logo'] = prependUploads($live_state['highest_bidder_logo'] ?? '', 'Bombay Gymkhana Logo.png');
    }

    return $live_state;
}

// HELPER FUNCTION: FETCH ALL PLAYERS WITH FORMATTED TEAM DATA
function fetchAllPlayersWithTeams($pdo, $auction_id) {
    $stmt = $pdo->prepare("
        SELECT p.id, p.player_name, p.category, p.base_price, p.current_price, p.status, p.pic, 
               p.age, p.gender, p.skills, p.skills_2 as skills2, p.description, p.notes, p.team_id,
               t.team_name as sold_team_name, t.team_logo as sold_team_logo
        FROM players p 
        LEFT JOIN teams t ON p.team_id = t.id 
        WHERE p.auction_id = ? 
        ORDER BY p.id ASC
    ");
    $stmt->execute([$auction_id]);
    $players = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($players as &$p) {
        $p['full_pic'] = prependUploads($p['pic'] ?? '', 'player.jpg');
        $p['sold_team_logo'] = !empty($p['sold_team_logo']) ? prependUploads($p['sold_team_logo'], 'Bombay Gymkhana Logo.png') : '';
        $p['status'] = trim($p['status'] ?? '');
    }
    unset($p);

    return $players;
}

// --- AJAX API ENDPOINT FOR LIVE POLLING ---
if (isset($_GET['ajax_poll']) || (isset($_GET['api']) && $_GET['api'] === 'live_data')) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    
    $live_state = getResolvedLiveAuctionState($pdo, $auction_id, $last_sold_clause);
    $live_metrics = function_exists('computeLiveFeedFinancialMetrics') ? computeLiveFeedFinancialMetrics($pdo, $auction_id, $live_state) : [];

    $teams_stmt = $pdo->prepare("SELECT id, team_name, team_logo, remaining_purse, initial_purse FROM teams WHERE auction_id = ? ORDER BY team_name ASC");
    $teams_stmt->execute([$auction_id]);
    $teams_raw = $teams_stmt->fetchAll(PDO::FETCH_ASSOC);

    $teams_response = [];
    foreach ($teams_raw as $tm) {
        $t_id = $tm['id'];
        $m = $live_metrics[$t_id] ?? [];
        
        $p_count_stmt = $pdo->prepare("SELECT COUNT(*) FROM players WHERE team_id = ? AND auction_id = ? AND LOWER(TRIM(status)) = 'sold'");
        $p_count_stmt->execute([$t_id, $auction_id]);
        $bought_count = (int)$p_count_stmt->fetchColumn();

        $squad_q = $pdo->prepare("SELECT player_name, category, current_price, pic FROM players WHERE team_id = ? AND auction_id = ? AND LOWER(TRIM(status)) = 'sold' ORDER BY player_name ASC");
        $squad_q->execute([$t_id, $auction_id]);
        $squad_players = $squad_q->fetchAll(PDO::FETCH_ASSOC);

        foreach ($squad_players as &$sp) {
            $sp['pic'] = prependUploads($sp['pic'] ?? '', 'player.jpg');
        }

        $teams_response[$t_id] = [
            'id' => $t_id,
            'name' => $tm['team_name'],
            'logo' => prependUploads($tm['team_logo'] ?? '', 'Bombay Gymkhana Logo.png'),
            'initial_purse' => $m['initial_purse'] ?? (float)$tm['initial_purse'],
            'balance' => $m['live_purse'] ?? (float)$tm['remaining_purse'],
            'max_bid' => $m['max_bid_allowed'] ?? 0.00,
            'count_str' => $bought_count . ' / ' . ($live_state['max_players_per_team'] ?? 12),
            'squad' => $squad_players
        ];
    }

    $all_players_live = fetchAllPlayersWithTeams($pdo, $auction_id);

    $updates_stmt = $pdo->prepare("
        SELECT p.*, t.team_name, t.team_logo 
        FROM players p 
        LEFT JOIN teams t ON p.team_id = t.id 
        WHERE p.auction_id = ? AND (LOWER(TRIM(p.status)) = 'sold' OR LOWER(TRIM(p.status)) = 'unsold') 
        {$updates_order_clause}
    ");
    $updates_stmt->execute([$auction_id]);
    $updates_feed_raw = $updates_stmt->fetchAll(PDO::FETCH_ASSOC);

    $formatted_updates = [];
    foreach ($updates_feed_raw as $uf) {
        $formatted_updates[] = [
            'id' => $uf['id'],
            'player_name' => $uf['player_name'],
            'status' => strtoupper(trim($uf['status'])),
            'team' => $uf['team_name'] ?? 'N/A',
            'team_logo' => prependUploads($uf['team_logo'] ?? '', 'Bombay Gymkhana Logo.png'),
            'price' => moneyFormatIndia($uf['current_price'] > 0 ? $uf['current_price'] : $uf['base_price'])
        ];
    }

    echo json_encode(utf8ize([
        'success' => true,
        'state' => $live_state,
        'teams' => $teams_response,
        'all_players' => $all_players_live,
        'updates_feed' => $formatted_updates
    ]));
    exit;
}

// SSR Master Query
$live_state = getResolvedLiveAuctionState($pdo, $auction_id, $last_sold_clause);

if (!$live_state) {
    $auc_fetch = $pdo->prepare("SELECT * FROM auctions WHERE id = ?");
    $auc_fetch->execute([$auction_id]);
    $auction = $auc_fetch->fetch(PDO::FETCH_ASSOC);
    if (!$auction) die("Error: Auction ID not found.");
    $live_state = [
        'auction_id' => $auction['id'],
        'auction_name' => $auction['auction_name'],
        'auction_logo' => $auction['auction_logo'],
        'sponsor_banner' => $auction['sponsor_banner'] ?? '',
        'sponsor_logos' => $auction['sponsor_logos'] ?? '',
        'banner_color' => $auction['banner_color'] ?? '',
        'bg_img' => $auction['bg_img'] ?? '',
        'theme_panel_color' => $auction['theme_panel_color'] ?? '',
        'theme_card_color' => $auction['theme_card_color'] ?? '',
        'theme_row_color' => $auction['theme_row_color'] ?? '',
        'theme_border_color' => $auction['theme_border_color'] ?? '',
        'current_player_id' => null
    ];
}

// Theme colors from auctions table (with defaults)
$default_banner_color = '#040940';
$default_background_image = './Assets/background.png';
$configured_banner_color = trim((string)($live_state['banner_color'] ?? ''));
$banner_color = preg_match('/^#[0-9a-fA-F]{6}$/', $configured_banner_color) ? $configured_banner_color : $default_banner_color;
$configured_bg_img = trim((string)($live_state['bg_img'] ?? ''));
$background_image_url = $configured_bg_img !== '' ? $configured_bg_img : $default_background_image;

$theme_panel_color = preg_match('/^#[0-9A-Fa-f]{6}$/', trim((string)($live_state['theme_panel_color'] ?? '')))
    ? trim($live_state['theme_panel_color'])
    : '#040940';

$theme_card_color = preg_match('/^#[0-9A-Fa-f]{6}$/', trim((string)($live_state['theme_card_color'] ?? '')))
    ? trim($live_state['theme_card_color'])
    : '#040b29';

$theme_row_color = preg_match('/^#[0-9A-Fa-f]{6}$/', trim((string)($live_state['theme_row_color'] ?? '')))
    ? trim($live_state['theme_row_color'])
    : '#08123b';

$theme_border_color = preg_match('/^#[0-9A-Fa-f]{6}$/', trim((string)($live_state['theme_border_color'] ?? '')))
    ? trim($live_state['theme_border_color'])
    : '#1e3c72';

$has_active_player = !empty($live_state['player_name']) && !empty($live_state['current_player_id']);
$current_status   = strtolower(trim($live_state['player_status'] ?? ''));
$is_player_sold   = $has_active_player && ($current_status === 'sold');
$is_player_unsold = $has_active_player && ($current_status === 'unsold');

$auction_logo_url   = prependUploads($live_state['auction_logo'] ?? '', 'Bombay Gymkhana Logo.png');
$player_pic_url     = prependUploads($live_state['pic'] ?? '', 'player.jpg');
$sponsor_banner_url = !empty($live_state['sponsor_banner']) ? prependUploads($live_state['sponsor_banner'], '') : '';

if (!empty($live_state['highest_bidder_logo']) && !$is_player_unsold) {
    $team_logo_url = prependUploads($live_state['highest_bidder_logo'] ?? '', 'Bombay Gymkhana Logo.png');
} else {
    $team_logo_url = $auction_logo_url;
}

$teams_stmt = $pdo->prepare("SELECT id, team_name, team_logo, remaining_purse, initial_purse FROM teams WHERE auction_id = ? ORDER BY team_name ASC");
$teams_stmt->execute([$auction_id]);
$teams = $teams_stmt->fetchAll(PDO::FETCH_ASSOC);

$live_metrics = function_exists('computeLiveFeedFinancialMetrics') ? computeLiveFeedFinancialMetrics($pdo, $auction_id, $live_state) : [];

$all_players = fetchAllPlayersWithTeams($pdo, $auction_id);

$updates_stmt = $pdo->prepare("
    SELECT p.*, t.team_name, t.team_logo 
    FROM players p 
    LEFT JOIN teams t ON p.team_id = t.id 
    WHERE p.auction_id = ? AND (LOWER(TRIM(p.status)) = 'sold' OR LOWER(TRIM(p.status)) = 'unsold') 
    {$updates_order_clause}
");
$updates_stmt->execute([$auction_id]);
$updates_feed = $updates_stmt->fetchAll(PDO::FETCH_ASSOC);

$initial_formatted_feed = [];
foreach ($updates_feed as $uf) {
    $initial_formatted_feed[] = [
        'id' => $uf['id'],
        'player_name' => $uf['player_name'],
        'status' => strtoupper(trim($uf['status'])),
        'team' => $uf['team_name'] ?? 'N/A',
        'team_logo' => prependUploads($uf['team_logo'] ?? '', 'Bombay Gymkhana Logo.png'),
        'price' => moneyFormatIndia($uf['current_price'] > 0 ? $uf['current_price'] : $uf['base_price'])
    ];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($live_state['auction_name']); ?> - Venue Display Console</title>
    <style>
        * { box-sizing: border-box; }
        :root{
            --panel: <?php echo htmlspecialchars($theme_panel_color, ENT_QUOTES, 'UTF-8'); ?>;
            --card: <?php echo htmlspecialchars($theme_card_color, ENT_QUOTES, 'UTF-8'); ?>;
            --row: <?php echo htmlspecialchars($theme_row_color, ENT_QUOTES, 'UTF-8'); ?>;
            --border: <?php echo htmlspecialchars($theme_border_color, ENT_QUOTES, 'UTF-8'); ?>;
        }

        @keyframes swipeNextOut {
            0% { opacity: 1; transform: translateX(0) scale(1) rotate(0deg); }
            50% { opacity: 0.2; transform: translateX(-120px) scale(0.85) rotate(-6deg); }
            100% { opacity: 1; transform: translateX(0) scale(1) rotate(0deg); }
        }
        .animate-swipe { animation: swipeNextOut 0.45s cubic-bezier(0.25, 1, 0.5, 1) forwards; }

        .team-card { 
            transition: transform 0.15s ease, box-shadow 0.15s ease; 
            height: 120px;
            box-sizing: border-box;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            overflow: hidden;
            width: 100%;
            min-width: 0;
        }
        .team-card:hover { transform: translateY(-2px); box-shadow: 0 4px 12px rgba(0, 0, 0, 0.25) !important; }

        .team-title-text {
            font-size: 11px;
            font-weight: 800;
            color: #ffffff;
            text-transform: uppercase;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            line-height: 1.2;
        }

        .team-count-badge {
            font-size: 10px;
            background: #ffffff;
            padding: 2px 6px;
            border-radius: 12px;
            color: var(--panel);
            font-weight: 800;
            flex-shrink: 0;
            line-height: 1;
        }

        .view-panel { display: none; width: 100%; box-sizing: border-box; }
        .view-panel.active-view { display: flex; flex-direction: column; }

        .section-toggle-btn {
            background: var(--panel); color: #ffffff; border: 1px solid var(--border);
            padding: 10px 20px; font-size: 13px; font-weight: 800; letter-spacing: 0.8px;
            text-transform: uppercase; border-radius: 6px; cursor: pointer; transition: all 0.25s ease;
            box-shadow: 0 2px 5px rgba(0,0,0,0.2);
        }
        .section-toggle-btn:hover { background: var(--border); border-color: #FFD700; color: #ffb45b; }
        .section-toggle-btn.active {
            background: linear-gradient(135deg, var(--border) 0%, var(--panel) 100%);
            border: 2px solid #FFD700; color: #ffb45b; box-shadow: 0 0 10px rgba(255, 215, 0, 0.3);
        }

        .player-cards-grid {
            display: grid; grid-template-columns: repeat(3, 1fr); gap: 15px;
            max-height: 520px; overflow-y: auto; padding-right: 5px; width: 100%; box-sizing: border-box;
        }

        .player-mini-card {
            background: linear-gradient(135deg, var(--panel) 0%, var(--border) 100%);
            border: 1px solid #e1e8ed; border-radius: 12px; padding: 12px;
            display: flex; align-items: center; gap: 12px; box-shadow: 0 4px 10px rgba(0,0,0,0.3);
            transition: transform 0.2s ease, border-color 0.2s ease; box-sizing: border-box; width: 100%; cursor: pointer;
        }
        .player-mini-card:hover { transform: translateY(-3px); border-color: #FFD700; }

        .player-card-img-wrap {
            width: 75px; height: 85px; border-radius: 8px; overflow: hidden;
            border: 2px solid #FFD700; background: #ffffff; flex-shrink: 0;
            display: flex; align-items: center; justify-content: center;
        }
        .player-card-img-wrap img { width: 100%; height: 100%; object-fit: contain; }

        .status-badge { font-size: 9px; font-weight: 800; padding: 3px 8px; border-radius: 10px; text-transform: uppercase; display: inline-block; }
        .status-sold { background: #27ae60; color: #ffffff; }
        .status-unsold { background: #e74c3c; color: #ffffff; }
        .status-auction { background: #3498db; color: #ffffff; }
        .status-upcoming { background: #f39c12; color: #ffffff; }

        .update-feed-card {
            background: linear-gradient(135deg, var(--panel) 0%, var(--border) 100%);
            border: 1px solid var(--border); border-left: 5px solid #FFD700; border-radius: 8px;
            padding: 14px 18px; display: flex; justify-content: space-between; align-items: center;
            box-shadow: 0 3px 8px rgba(0,0,0,0.25); transition: transform 0.2s ease, border-color 0.2s ease;
        }
        .update-feed-card:hover { transform: translateX(4px); border-color: #FFD700; }
        .update-feed-card.sold-type { border-left-color: #27ae60; }
        .update-feed-card.unsold-type { border-left-color: #e74c3c; }

        .all-teams-grid {
            display: grid; grid-template-columns: repeat(2, 1fr); gap: 20px;
            max-height: 580px; overflow-y: auto; padding-right: 5px;
        }

        .team-full-card {
            background: var(--card); border: 1px solid var(--border); border-radius: 12px;
            padding: 15px; display: flex; flex-direction: column; gap: 12px; box-shadow: 0 6px 18px rgba(0,0,0,0.4);
        }
        .team-full-header { display: flex; align-items: center; gap: 12px; }
        .team-full-logo {
            width: 50px; height: 50px; background: #ffffff; border-radius: 8px; padding: 4px;
            display: flex; align-items: center; justify-content: center; flex-shrink: 0; border: 2px solid #FFD700;
        }
        .team-full-logo img { max-width: 100%; max-height: 100%; object-fit: contain; }

        .team-stats-bar {
            display: grid; grid-template-columns: repeat(4, 1fr); gap: 6px;
            background: var(--row); padding: 8px; border-radius: 8px; text-align: center;
        }
        .stat-box-title { font-size: 9px; color: #ded3ee; font-weight: 800; text-transform: uppercase; }
        .stat-box-val { font-size: 13px; font-weight: 800; margin-top: 2px; }

        .team-player-list { display: flex; flex-direction: column; gap: 6px; max-height: 220px; overflow-y: auto; padding-right: 4px; }
        .team-player-item { display: flex; justify-content: space-between; align-items: center; background: var(--row); padding: 10px 12px; border-radius: 6px; font-size: 12px; }
        .price-badge { background: #f39c12; color: #ffffff; font-weight: 800; padding: 4px 12px; border-radius: 12px; font-size: 12px; }

        .player-modal-overlay {
            display: none; position: fixed; top: 0; left: 0; width: 100vw; height: 100vh;
            background: rgba(2, 5, 28, 0.85); z-index: 9999; align-items: center; justify-content: center; backdrop-filter: blur(6px);
        }
        .player-modal-card {
            background: linear-gradient(135deg, var(--panel) 0%, var(--border) 100%);
            border: 2px solid #FFD700; border-radius: 16px; width: 450px; max-width: 92%; max-height: 90vh;
            padding: 22px 20px 20px 20px; position: relative; box-shadow: 0 12px 35px rgba(0,0,0,0.8), 0 0 15px rgba(255, 215, 0, 0.2);
            display: flex; flex-direction: column; align-items: center; gap: 12px; overflow-y: auto;
        }
        .modal-close-btn {
            position: absolute; top: 12px; right: 12px; background: #FFD700; color: var(--panel); border: none;
            width: 30px; height: 30px; border-radius: 50%; font-size: 15px; font-weight: 800; cursor: pointer;
            display: flex; align-items: center; justify-content: center; box-shadow: 0 2px 8px rgba(0,0,0,0.4);
        }
        .modal-player-title { font-size: 22px; font-weight: 800; color: #ffb45b; margin: 0; text-align: center; text-transform: uppercase; letter-spacing: 0.8px; }
        .modal-player-img { width: 180px; height: 180px; border-radius: 12px; object-fit: contain; border: 3px solid #FFD700; box-shadow: 0 6px 16px rgba(0,0,0,0.4); background: var(--panel); }
        .modal-info-list { width: 100%; display: flex; flex-direction: column; gap: 6px; margin-top: 5px; }
        .modal-info-row { background: rgba(30, 60, 114, 0.4); border: 1px solid rgba(255, 215, 0, 0.2); padding: 8px 12px; border-radius: 6px; font-size: 12px; color: #eee6f7; display: flex; justify-content: space-between; align-items: center; }
        .modal-info-label { font-weight: 700; color: #ffb45b; text-transform: uppercase; font-size: 11px; letter-spacing: 0.5px; }
        .modal-info-val { color: #ffffff; font-weight: 700; text-align: right; max-width: 60%; word-break: break-word; }

        .live-stage-layout {
            display: grid;
            grid-template-columns: minmax(0, 1fr);
            min-height: 480px;
            width: 100%;
        }
        #sec-0 {
            padding-top: 32px;
        }

        .center-stage-container {
            display: flex;
            align-items: flex-start;
            justify-content: center;
            width: min(100%, 925px);
            gap: 40px;
        }
        #left-detail-card, #right-detail-card {
            align-self: flex-start;
        }
        /* The first view uses a single, centered stage; team information remains
           available in the other views but is intentionally not displayed here. */
        #sec-0 .live-stage-layout > div:last-child {
            display: none !important;
        }
        #active-stage-container {
            width: min(100%, 925px) !important;
            align-items: flex-start !important;
        }
        #active-stage-container:has(.center-stage-container.no-player-details) {
            width: min(100%, 525px) !important;
        }
        .center-stage-container > div[style*="width: 340px"] {
            width: 525px !important;
            height: 625px !important;
        }
        #main-player-card {
            width: 525px !important;
            height: 625px !important;
        }
        #main-player-card > div:nth-child(2) > div {
            width: 425px !important;
            height: 370px !important;
            max-width: 92% !important;
        }
        #right-detail-card {
            width: 360px !important;
            padding: 24px !important;
            gap: 18px !important;
        }
        /* Scale the live-view labels and values to match the enlarged cards. */
        #p-name { font-size: 34px !important; }
        #p-category { font-size: 20px !important; }
        #profile-info-strip span:first-child { font-size: 15px !important; }
        #profile-info-strip span:last-child { font-size: 22px !important; }
        #main-player-card > div:last-child { font-size: 22px !important; }
        #right-detail-card > div > span:first-child { font-size: 20px !important; }
        #right-detail-card > div > span:last-child { font-size: 23px !important; line-height: 1.35 !important; margin-top: 7px !important; }
        #right-detail-card #p-desc {
            white-space: pre-line;
            overflow-wrap: anywhere;
            line-height: 1.5 !important;
        }
        .bid-display-bar #live-bid-info-container > span:first-child,
        .bid-display-bar #sold-badge-div span:first-child,
        .bid-display-bar #unsold-badge-div span:first-child { font-size: 19px !important; }
        #sold-price-val { color: #ffffff !important; }
        #current-bid-val, #sold-price-val, #unsold-price-val { font-size: 36px !important; }
        #highest-bidder-name-val, #sold-team-name-val { font-size: 19px !important; }
        .bid-display-bar {
            width: 525px !important;
            max-width: 100% !important;
            align-self: flex-start;
            margin-top: 0 !important;
            transform: none;
        }
        .center-stage-container.no-player-details {
            width: min(100%, 525px);
            transform: none;
        }

        .teams-summary-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 15px;
            margin-bottom: 20px;
        }

        .app-header {
            display: grid;
            grid-template-columns: 1fr 2fr 1fr;
            align-items: center;
            background: var(--panel);
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 8px 20px;
            box-shadow: 0 4px 12px rgba(0,0,0,0.3);
            height: 70px;
            flex-shrink: 0;
            width: 100%;
            box-sizing: border-box;
        }

        .sponsor-banner-container {
            width: 100%;
            display: flex;
            justify-content: center;
            align-items: center;
            margin-bottom: 4px;
        }
        .sponsor-banner-container img {
            max-height: 80px;
            max-width: 100%;
            object-fit: contain;
            border-radius: 8px;
        }
        /* The sponsor strip and auction header are intentionally removed. */
        #sponsor-banner-wrap,
        #app-header {
            display: none !important;
        }

        .sold-badge-container {
            position: relative;
            background: transparent;
            z-index: 10;
            display: <?php echo $is_player_sold ? 'flex' : 'none'; ?>;
            align-items: center;
            justify-content: center;
            animation: soldPopIn 0.4s cubic-bezier(0.175, 0.885, 0.32, 1.275) forwards;
            overflow: visible;
        }

        .unsold-badge-container {
            position: relative;
            background: transparent;
            z-index: 10;
            display: <?php echo $is_player_unsold ? 'flex' : 'none'; ?>;
            align-items: center;
            justify-content: center;
            animation: soldPopIn 0.4s cubic-bezier(0.175, 0.885, 0.32, 1.275) forwards;
            overflow: visible;
        }

        @keyframes soldPopIn {
            0% { opacity: 0; transform: scale(0.2) rotate(-10deg); }
            100% { opacity: 1; transform: scale(1) rotate(0deg); }
        }

        .flower-petal {
            position: absolute;
            font-size: 14px;
            pointer-events: none;
            animation: flowerSplash 1.8s ease-out infinite;
            opacity: 0;
        }

        @keyframes flowerSplash {
            0% { transform: translate(0, 0) scale(0.4) rotate(0deg); opacity: 1; }
            50% { opacity: 0.9; }
            100% { transform: translate(var(--dx), var(--dy)) scale(1.2) rotate(360deg); opacity: 0; }
        }

        .prelive-logo-card {
            background: #ffffff;
            border-radius: 20px;
            padding: 25px;
            box-shadow: 0 14px 35px rgba(0,0,0,0.5);
            border: 4px solid #FFD700;
            max-width: 500px;
            width: 90%;
            max-height: 430px;
            display: flex;
            align-items: center;
            justify-content: center;
            box-sizing: border-box;
            animation: fadeIn 0.4s ease-in-out;
        }
        .prelive-logo-card img {
            max-width: 100%;
            max-height: 380px;
            object-fit: contain;
        }

        @keyframes fadeIn {
            from { opacity: 0; transform: scale(0.95); }
            to { opacity: 1; transform: scale(1); }
        }

        @media (max-width: 1024px) {
            .live-stage-layout { grid-template-columns: 1fr; gap: 10px; }
            .player-cards-grid { grid-template-columns: repeat(2, 1fr); }
            .teams-summary-grid { grid-template-columns: repeat(2, 1fr); }
            .center-stage-container { gap: 10px; }

            #left-detail-card, #right-detail-card {
                width: 100% !important; max-width: 360px !important; height: auto !important;
                margin-left: 0 !important; text-align: center !important;
                align-items: center !important; justify-content: center !important;
            }
            #active-stage-container { width: 100% !important; align-items: center !important; }
            .center-stage-container > div[style*="width: 340px"], #main-player-card { width: 100% !important; }
            #right-detail-card { width: 100% !important; }
            .bid-display-bar { width: 100% !important; transform: none; align-self: center; }
            .center-stage-container.no-player-details { transform: none; }
        }

        @media (max-width: 768px) {
            body { padding: 8px !important; }
            .app-header { display: flex; flex-direction: column; height: auto; padding: 10px; text-align: center; gap: 8px; }
            .live-stage-layout { display: flex; flex-direction: column; min-height: auto; }
            .center-stage-container { flex-direction: column; align-items: center; }
            .bid-display-bar { margin-top: 5px !important; max-width: 100% !important; justify-content: space-between !important; }
            .player-cards-grid, .all-teams-grid, .teams-summary-grid { grid-template-columns: 1fr; }
            .section-toggle-btn { width: 100%; text-align: center; }
            #teams-live-cards-container { grid-template-columns: 1fr 1fr !important; gap: 8px !important; }
        }

        img { -webkit-user-drag: none; user-select: none; pointer-events: none; }
        /* Black theme; typography retains the existing declarations. */
        :root { --panel: #111111; --card: #181818; --row: #242424; --border: #444444; }
        #app-body { background: #000000 !important; color: #eeeeee !important; }
        #app-header { background: #111111 !important; }
        #main-player-card, .bid-display-bar {
            background: #151515 !important;
            border-color: #444444 !important;
        }
        #main-player-card > div:nth-child(2) > div {
            background: #191919;
            border-color: #292929 !important;
        }
        #profile-info-strip { background: #202020 !important; border-color: #444444 !important; }
        #profile-info-strip span, #live-bid-info-container > span:first-child {
            color: #eeeeee !important;
        }
        #highest-bidder-name-val, #sold-team-name-val { color: #dddddd !important; }
        #right-detail-card { flex-shrink: 0; }

        /* Dense, full-viewport layouts for squads, player pools and auction history. */
        .full-screen-data-view.active-view {
            position: fixed;
            inset: 6px;
            width: auto !important;
            height: auto !important;
            margin: 0;
            padding: 12px !important;
            z-index: 20;
            overflow: hidden;
            min-height: 0;
        }
        .full-screen-data-view > h3 {
            flex: 0 0 auto;
            margin: 0 0 10px !important;
        }
        .full-screen-data-view > div {
            flex: 1 1 0;
            min-height: 0;
            max-height: none !important;
            overflow-y: auto !important;
            overflow-x: hidden;
            align-content: start;
            scrollbar-gutter: stable;
        }
        .full-screen-data-view .player-cards-grid {
            grid-template-columns: repeat(auto-fill, minmax(260px, 1fr));
            gap: 8px;
            padding-right: 0;
        }
        .full-screen-data-view .player-mini-card { padding: 8px; gap: 8px; min-width: 0; }
        .full-screen-data-view .player-card-img-wrap { width: 52px; height: 64px; }
        .full-screen-data-view .player-mini-card > div:last-child { min-width: 0; }
        .full-screen-data-view .player-mini-card h4 { overflow-wrap: anywhere; }
        #squads-container { grid-template-columns: minmax(0, 1fr) !important; height: 100%; overflow: hidden !important; }
        #squads-container > div { height: 100%; min-height: 0; padding: 12px !important; gap: 10px !important; overflow: hidden; }
        #squads-container > div > div:first-child { flex-shrink: 0; }
        #squads-container > div > div:last-child {
            grid-template-columns: repeat(var(--squad-columns, 6), minmax(0, 1fr)) !important;
            grid-template-rows: repeat(var(--squad-rows, 3), minmax(0, 1fr));
            gap: 8px !important; flex: 1; min-height: 0;
        }
        #squads-container > div > div:last-child > div { min-width: 0; min-height: 0; overflow: hidden; }
        #squads-container > div > div:last-child > div > div:first-child {
            --photo-size: max(24px, min(160px, calc((100vw - 100px) / var(--squad-columns, 6) - 12px), calc((100dvh - 200px) / var(--squad-rows, 3) - 65px)));
            width: var(--photo-size) !important;
            height: var(--photo-size) !important;
            aspect-ratio: 1;
            flex: 0 0 auto;
            border-radius: 6px !important;
        }
        #squads-container > div > div:last-child > div > div:last-child { flex-shrink: 0; }
        #squads-container > div > div:first-child > div:first-child { width: 64px !important; height: 64px !important; }
        #squads-container > div > div:first-child h4 { font-size: 26px !important; }
        #squads-container > div > div:last-child img { object-fit: cover !important; }
        #squads-container h5 { white-space: normal !important; overflow-wrap: anywhere; }
        #history-container {
            display: grid !important;
            grid-template-columns: minmax(0, 1fr);
            gap: 8px !important;
        }
        #history-container .update-feed-card { padding: 8px 10px; gap: 8px; min-width: 0; }
        #history-container .update-feed-card > div { min-width: 0; gap: 8px !important; }
        #history-container .update-feed-card > div > div { min-width: 0; overflow-wrap: anywhere; }
        #history-container .update-feed-card > span { flex-shrink: 0; }
        #history-container > div:only-child:not(.update-feed-card) { grid-column: 1 / -1; }
        @media (max-width: 600px) {
            .full-screen-data-view.active-view { inset: 3px; padding: 8px !important; }
            .full-screen-data-view .player-cards-grid,
            #squads-container, #history-container { grid-template-columns: minmax(0, 1fr) !important; }

        }

        /* Larger, high-contrast bidding details for the venue display. */
        .bid-display-bar { padding: 14px 18px !important; min-height: 148px; gap: 16px !important; }
        .bid-display-bar #current-bid-val,
        .bid-display-bar #sold-price-val,
        .bid-display-bar #unsold-price-val {
            font-size: 56px !important; font-weight: 900 !important;
            line-height: 1.05 !important; font-variant-numeric: tabular-nums;
        }
        .bid-display-bar #current-bid-val { color: #4ade80 !important; }
        .bid-display-bar #unsold-price-val { color: #ff7373 !important; }
        .bid-display-bar #live-bid-info-container > span:first-child,
        .bid-display-bar #sold-badge-div > div:last-child > span:first-child,
        .bid-display-bar #unsold-badge-div > div:last-child > span:first-child {
            font-size: 25px !important; color: #ffffff !important;
            line-height: 1.2 !important;
        }
        .bid-display-bar #highest-bidder-name-val,
        .bid-display-bar #sold-team-name-val {
            font-size: 24px !important; color: #ffffff !important;
            line-height: 1.2 !important; margin-top: 6px !important;
            overflow-wrap: anywhere;
        }
        .bid-display-bar #live-bid-info-container,
        .bid-display-bar #sold-badge-div,
        .bid-display-bar #unsold-badge-div { min-width: 0; }
        .bid-display-bar #sold-badge-div,
        .bid-display-bar #unsold-badge-div { flex-wrap: wrap; }
        @media (max-width: 600px) {
            .bid-display-bar #current-bid-val,
            .bid-display-bar #sold-price-val,
            .bid-display-bar #unsold-price-val { font-size: 44px !important; }
            .bid-display-bar { gap: 10px !important; padding: 12px !important; }
        }

        /* Purple surfaces with orange accents and high-contrast information. */
        :root {
            --panel: #241236 !important;
            --card: #301b46 !important;
            --row: #3a2252 !important;
            --border: #543266 !important;
        }
        #app-body {
            background: radial-gradient(ellipse at top right, #45205f 0%, #211030 50%, #160b23 100%) !important;
            color: #ffffff !important;
        }
        #app-header { background: #301447 !important; border-bottom: 2px solid #ff952f; }
        #main-player-card, .bid-display-bar {
            background: #241236 !important; border-color: #9b6ec3 !important;
        }
        #main-player-card > div:first-child,
        #main-player-card > div:last-child {
            background: linear-gradient(110deg, #522278, #301447) !important;
            color: #ffffff !important;
        }
        #main-player-card > div:nth-child(2) > div {
            background: #301b46 !important; border-color: #765294 !important;
        }
        #profile-info-strip { background: #3a2252 !important; border-color: #765294 !important; }
        #profile-info-strip span, #p-name, #p-category,
        #highest-bidder-name-val, #sold-team-name-val, #sold-price-val { color: #ffffff !important; }
        #right-detail-card { background: #241236 !important; border-color: #9b6ec3 !important; }
        #right-detail-card > div > span:first-child,
        .view-panel > h3, .modal-player-title, .modal-info-label { color: #ffb45b !important; }
        #right-detail-card > div > span:last-child { color: #ffffff !important; }
        .section-toggle-btn.active { border-color: #ff952f !important; color: #ffb45b !important; }
        .player-card-img-wrap, .team-full-logo, .modal-player-img { border-color: #ff952f !important; }
        .player-mini-card { border-color: #9b6ec3 !important; }
        .modal-info-row { background: #3a2252 !important; border-color: #765294 !important; }
        .stat-box-title { color: #ded3ee !important; }
        .price-badge, .status-upcoming, .close-modal-btn {
            background: #ff952f !important; color: #241236 !important;
        }
        .status-sold { background: #166534 !important; color: #ffffff !important; }
        .status-unsold { background: #9f1239 !important; color: #ffffff !important; }
        .status-auction { background: #6b21a8 !important; color: #ffffff !important; }
        #history-container .update-feed-card > span { background: #522278 !important; color: #ffffff !important; border: 1px solid #ff952f; }
        #max-bids-container strong, .team-max-bid, .team-bal-val { color: #ffffff !important; }
        .bid-display-bar #current-bid-val { color: #ffb45b !important; }
        .bid-display-bar #unsold-price-val { color: #fda4af !important; }
    </style>

    <script>
        document.addEventListener('contextmenu', event => event.preventDefault());
        document.addEventListener('keydown', (e) => {
            if (e.ctrlKey && (e.key === 's' || e.key === 'u') || e.key === 'F12') {
                e.preventDefault();
            }
        });
    </script>
</head>
<body id="app-body" style="box-sizing: border-box; margin: 0; padding: 10px 15px; font-family: 'Segoe UI', Arial, sans-serif; background-image: url(<?php echo htmlspecialchars(json_encode($background_image_url), ENT_QUOTES, 'UTF-8'); ?>); background-size: cover; background-position: center; background-repeat: no-repeat; color: #ffffff; min-height: 100vh; width: 100vw; max-width: 100%; display: flex; flex-direction: column; gap: 12px; overflow-y: auto; overflow-x: hidden;">

    <!-- TOP SPONSOR BANNER -->
    <div id="sponsor-banner-wrap" class="sponsor-banner-container" style="display: <?php echo !empty($sponsor_banner_url) ? 'flex' : 'none'; ?>;">
        <img id="sponsor-banner-img" src="<?php echo htmlspecialchars($sponsor_banner_url); ?>" alt="Sponsor Banner">
    </div>

    <!-- HEADER WITH AUCTION LOGO & SPONSOR LOGOS SLIDESHOW -->
    <header id="app-header" class="app-header" style="background: <?php echo htmlspecialchars($theme_panel_color, ENT_QUOTES, 'UTF-8'); ?>;">
        <div style="display: flex; align-items: center; gap: 12px;">
            <img id="auction-logo-img" src="<?php echo htmlspecialchars($auction_logo_url); ?>" alt="Auction Logo" style="height: 52px; max-width: 160px; object-fit: contain; border-radius: 4px;">
        </div>
        <div style="text-align: center;">
            <h1 style="font-size: 24px; letter-spacing: 1.1px; color: #ffb45b; text-transform: uppercase; margin: 0; font-weight: 800;"><?php echo htmlspecialchars($live_state['auction_name']); ?></h1>
        </div>
        <div style="display: flex; margin-left: auto; align-items: center; gap: 10px; height: 50px;" id="sponsor-logos-header-wrap">
            <img id="sponsor-logo-slide-img" src="BG_Logo.pdf.png" alt="Sponsor Logo" style="height: 45px; width: auto; object-fit: contain;" onerror="this.style.display='none'">
        </div>
    </header>

    <!-- VENUE DISPLAY CONTAINER FOR ALL 9 SECTIONS -->
    <div style="display: flex; flex-direction: column; gap: 15px; flex-grow: 1; width: 100%; box-sizing: border-box;">

        <!-- 1. LIVE AUCTION STAGE SECTION -->
        <div id="sec-0" class="view-panel active-view">
            <div class="live-stage-layout">
                
                <!-- CENTER STAGE AREA -->
                <div style="display: flex; flex-direction: column; justify-content: center; align-items: center; height: 100%; gap: 12px; position: relative;">
                    
                    <!-- PRE-LIVE AUCTION LOGO VIEW -->
                    <div id="prelive-stage-container" style="display: <?php echo !$has_active_player ? 'flex' : 'none'; ?>; flex-direction: column; align-items: center; justify-content: center; width: 100%; min-height: 420px; box-sizing: border-box;">
                        <div class="prelive-logo-card">
                            <img id="prelive-auction-logo-img" src="<?php echo htmlspecialchars($auction_logo_url); ?>" alt="<?php echo htmlspecialchars($live_state['auction_name']); ?>">
                        </div>
                    </div>

                    <!-- ACTIVE PLAYER AUCTION STAGE VIEW (CURRENT, LAST SOLD, OR LAST UNSOLD) -->
                    <div id="active-stage-container" style="display: <?php echo $has_active_player ? 'flex' : 'none'; ?>; flex-direction: column; align-items: center; justify-content: center; width: 100%; gap: 12px;">
                        
                        <div id="center-stage-container" class="center-stage-container<?php echo (!empty(trim((string)($live_state['description'] ?? ''))) || !empty(trim((string)($live_state['notes'] ?? ''))) || !empty(trim((string)($live_state['skills'] ?? ''))) || !empty(trim((string)($live_state['skills2'] ?? '')))) ? '' : ' no-player-details'; ?>">
                            <!-- LEFT DETAILS CARD (kept hidden - matches index.php logic; all details now render on the RIGHT side) -->
                            <div id="left-detail-card" style="display: none;">
                                <div style="margin-top: 8px;">
                                    <span style="font-size: 11px; font-weight: 800; color: #ffb45b; text-transform: uppercase; display: block;">PAST YEAR VALUE</span>
                                    <span id="p-desc-hidden" style="font-size: 12px; font-weight: 700; color: #e0e0e0; line-height: 1.2; display: block; margin-top: 2px;">
                                        <?php echo !empty($live_state['description']) ? formatVenueDescription($live_state['description']) : 'No description available.'; ?>
                                    </span>
                                </div>
                                <div id="note-section-hidden"<?php echo empty(trim((string)($live_state['notes'] ?? ''))) ? ' style="display: none;"' : ''; ?>>
                                    <span style="font-size: 11px; font-weight: 800; color: #ffb45b; text-transform: uppercase; display: block;">PAST YEAR TEAM</span>
                                    <span id="p-note-hidden" style="font-size: 12px; font-weight: 700; color: #e0e0e0; line-height: 1.2; display: block; margin-top: 2px;">
                                        <?php echo !empty($live_state['notes']) ? htmlspecialchars($live_state['notes']) : '-'; ?>
                                    </span>
                                </div>
                            </div>

                            <!-- MAIN PLAYER CARD -->
                            <div style="display: flex; align-items: center; justify-content: center; width: 340px; max-width: 100%; height: 410px; position: relative;">
                                <div id="main-player-card" style="background: #ffffff; border-radius: 20px; width: 360px; max-width: 100%; height: 410px; box-shadow: 0 14px 32px rgba(0, 0, 0, 0.16); z-index: 3; display: flex; flex-direction: column; justify-content: space-between; overflow: hidden; position: relative; border: 1px solid #e1e8ed; margin-bottom: 10px;">
                                    <div style="background: linear-gradient(135deg, var(--border) 0%, var(--panel) 100%); color: #ffffff; text-align: center; padding: 12px 10px;">
                                        <h2 id="p-name" style="font-size: 22px; font-weight: 800; letter-spacing: 0.5px; text-transform: uppercase; line-height: 1.1; margin: 0;">
                                            <?php echo !empty($live_state['player_name']) ? htmlspecialchars($live_state['player_name']) : 'NO ACTIVE PLAYER'; ?>
                                        </h2>
                                        <div style="display: flex; justify-content: center; align-items: center; margin-top: 4px;">
                                            <span id="p-category" style="font-size: 11px; font-weight: 700; letter-spacing: 0.8px; text-transform: uppercase; opacity: 0.9;">
                                                <?php echo !empty($live_state['category']) ? htmlspecialchars($live_state['category']) : 'WAITING'; ?>
                                            </span>
                                        </div>
                                    </div>

                                    <div style="display: flex; justify-content: center; align-items: center; margin: 6px 0;">
                                        <div style="width: 270px; height: 235px; max-width: 90%; border-radius: 40px; display: flex; justify-content: center; align-items: center; overflow: hidden; border: 4px solid #ffffff; box-shadow: 0 0px 25px rgba(0,0,0,0.1);">
                                            <img id="p-img" src="<?php echo htmlspecialchars($player_pic_url); ?>" alt="Player Photo" style="width: 100%; height: 100%; object-fit: contain;">
                                        </div>
                                    </div>

                                       <div id="profile-info-strip" style="display: flex; justify-content: space-around; align-items: center; padding: 6px 10px; background: #f8fafc; border-top: 1px solid #e2e8f0; border-bottom: 1px solid #e2e8f0; width: 100%; box-sizing: border-box;">
                                            <div id="profile-player-id-field" style="text-align: center; flex: 1;">
                                                <span style="font-size: 9px; font-weight: 800; color: #ffffff; text-transform: uppercase; display: block;">PLAYER ID</span>
                                                <span id="p-id" style="font-size: 12px; font-weight: 700; color: #ffffff; display: block;">
                                                    #<?php echo !empty($live_state['current_player_id']) ? $live_state['current_player_id'] : '-'; ?>
                                                </span>
                                            </div>
                                            <div id="profile-age-field" style="text-align: center; flex: 1;<?php echo empty(trim((string)($live_state['age'] ?? ''))) ? ' display: none;' : ''; ?>">
                                                <span style="font-size: 9px; font-weight: 800; color: #ffffff; text-transform: uppercase; display: block;">AGE</span>
                                                <span id="p-age" style="font-size: 12px; font-weight: 700; color: #ffffff; display: block;">
                                                    <?php echo !empty($live_state['age']) ? htmlspecialchars($live_state['age']) . ' Yrs' : '-'; ?>
                                                </span>
                                            </div>
                                            <div id="profile-gender-field" style="text-align: center; flex: 1;<?php echo empty(trim((string)($live_state['gender'] ?? ''))) ? ' display: none;' : ''; ?>">
                                                <span style="font-size: 9px; font-weight: 800; color: #ffffff; text-transform: uppercase; display: block;">GENDER</span>
                                                <span id="p-gender" style="font-size: 12px; font-weight: 700; color: #ffffff; display: block;">
                                                    <?php echo !empty($live_state['gender']) ? htmlspecialchars($live_state['gender']) : '-'; ?>
                                                </span>
                                            </div>
                                        </div>

                                    <div style="background: linear-gradient(90deg, var(--border) 0%, var(--panel) 100%); color: #ffffff; text-align: center; padding: 10px 10px; font-size: 13px; font-weight: 800; letter-spacing: 0.5px;">
                                        BASE PRICE <span id="p-base"><?php echo !empty($live_state['base_price']) ? moneyFormatIndia($live_state['base_price']) : '-'; ?></span>
                                    </div>
                                </div>
                            </div>

                            <!-- RIGHT DETAILS CARD (now holds Description, Note, Skill 1 & Skill 2 together - same logic as index.php) -->
                            <div id="right-detail-card" style="background: var(--panel); border-radius: 12px; width: 180px; min-height: 0; padding: 16px; box-shadow: 0 8px 20px rgba(0,0,0,0.12); border: 1px solid var(--border); display: <?php echo (!empty(trim((string)($live_state['description'] ?? ''))) || !empty(trim((string)($live_state['notes'] ?? ''))) || !empty(trim((string)($live_state['skills'] ?? ''))) || !empty(trim((string)($live_state['skills2'] ?? '')))) ? 'flex' : 'none'; ?>; flex-direction: column; gap: 14px; text-align: left; z-index: 5; margin-left: 0; box-sizing: border-box;">
                                <div id="skill1-section"<?php echo empty(trim((string)($live_state['skills'] ?? ''))) ? ' style="display: none;"' : ''; ?>>
                                    <span style="font-size: 11px; font-weight: 800; color: #ffb45b; text-transform: uppercase; display: block;">PRIMARY ROLE</span>
                                    <span id="p-skills" style="font-size: 13px; font-weight: 700; color: #ffffff; line-height: 1.3; display: block; margin-top: 4px;">
                                        <?php echo !empty($live_state['skills']) ? htmlspecialchars($live_state['skills']) : '-'; ?>
                                    </span>
                                </div>
                                 <div id="skill2-section"<?php echo empty(trim((string)($live_state['skills2'] ?? ''))) ? ' style="display: none;"' : ''; ?>>
                                    <span style="font-size: 11px; font-weight: 800; color: #ffb45b; text-transform: uppercase; display: block;">ACB S6 STASTISTICS</span>
                                    <span id="p-skills2" style="font-size: 13px; font-weight: 700; color: #ffffff; line-height: 1.3; display: block; margin-top: 4px;">
                                        <?php echo !empty($live_state['skills2']) ? htmlspecialchars($live_state['skills2']) : '-'; ?>
                                    </span>
                                </div>
                                <div id="note-section-right"<?php echo empty(trim((string)($live_state['notes'] ?? ''))) ? ' style="display: none;"' : ''; ?>>
                                    <span style="font-size: 11px; font-weight: 800; color: #ffb45b; text-transform: uppercase; display: block;">PAST YEAR TEAM</span>
                                    <span id="p-note" style="font-size: 12px; font-weight: 700; color: #e0e0e0; line-height: 1.2; display: block; margin-top: 2px;"><?php echo !empty($live_state['notes']) ? htmlspecialchars($live_state['notes']) : ''; ?></span>
                                </div>
                                <div id="description-section"<?php echo empty(trim((string)($live_state['description'] ?? ''))) ? ' style="display: none;"' : ''; ?>>
                                    <span style="font-size: 11px; font-weight: 800; color: #ffb45b; text-transform: uppercase; display: block;">PAST YEAR VALUE</span>
                                    <span id="p-desc" style="font-size: 12px; font-weight: 700; color: #e0e0e0; line-height: 1.2; display: block; margin-top: 2px;"><?php echo !empty($live_state['description']) ? formatVenueDescription($live_state['description']) : ''; ?></span>
                                </div>
                            </div>
                        </div>

                        <!-- CURRENT BID / STATUS DISPLAY BAR -->
                        <div class="bid-display-bar" style="display: flex; align-items: center; justify-content: center; gap: 20px; background: #ffffff; border: 1px solid #e1e8ed; border-radius: 12px; padding: 8px 15px; width: 100%; max-width: 500px; box-shadow: 0 4px 12px rgba(0,0,0,0.03); box-sizing: border-box; margin-top: -10px; position: relative;">
                            <div style="display: flex; align-items: center; flex-shrink: 0;">
                                <div style="width: 85px; height: 60px; background: #f9fafa; display: flex; align-items: center; justify-content: center; box-shadow: 0 4px 10px rgba(0,0,0,0.15); overflow: hidden; border-radius: 8px; position: relative;">
                                    <img id="leading-team-logo" src="<?php echo htmlspecialchars($team_logo_url); ?>" alt="Team Logo" style="display: block; width: 100%; height: 100%; object-fit: contain; z-index: 2;">
                                </div>
                            </div>

                            <!-- LIVE BID CONTAINER -->
                            <div id="live-bid-info-container" style="display: <?php echo (!$is_player_sold && !$is_player_unsold) ? 'flex' : 'none'; ?>; flex-direction: column; align-items: flex-start; text-align: left; flex-grow: 1;">
                                <span style="font-size: 11px; text-transform: uppercase; color: #ffffff; font-weight: 800; letter-spacing: 0.5px;">Current Bid</span>
                                <span id="current-bid-val" style="font-size: 22px; font-weight: 800; color: #028438; line-height: 1.1;">
                                    <?php echo moneyFormatIndia($live_state['current_highest_bid'] ?? 0); ?>
                                </span>
                                <span id="highest-bidder-name-val" style="font-size: 11px; font-weight: 800; color: var(--border); margin-top: 2px;">
                                    <?php echo !empty($live_state['highest_bidder_name']) ? htmlspecialchars($live_state['highest_bidder_name']) : 'OPENING PRICE'; ?>
                                </span>
                            </div>

                            <!-- SOLD OVERLAY BADGE -->
                            <div id="sold-badge-div" class="sold-badge-container" style="display: <?php echo $is_player_sold ? 'flex' : 'none'; ?>; align-items: center; gap: 12px; background: transparent; border: none; box-shadow: none; padding: 0;">
                                <div style="background: linear-gradient(135deg, #27ae60 0%, #1e8449 100%); color: #ffffff; font-weight: 900; font-size: 16px; letter-spacing: 1.5px; text-transform: uppercase; padding: 6px 16px; border-radius: 20px; border: 2px solid #ffffff; box-shadow: 0 0 15px rgba(39, 174, 96, 0.8); position: relative; flex-shrink: 0;">
                                    <span>SOLD</span>
                                    <div id="flower-splash-box"></div>
                                </div>
                                <div style="display: flex; flex-direction: column; align-items: flex-start; text-align: left;">
                                    <span style="font-size: 10px; text-transform: uppercase; color: #ffffff; font-weight: 800; letter-spacing: 0.5px;">SOLD PRICE</span>
                                    <span id="sold-price-val" style="font-size: 20px; font-weight: 800; color: #86efac; line-height: 1.1;">
                                        <?php echo moneyFormatIndia($live_state['current_highest_bid'] ?? 0); ?>
                                    </span>
                                    <span id="sold-team-name-val" style="font-size: 11px; font-weight: 800; color: var(--border); margin-top: 2px; text-transform: uppercase;">
                                        <?php echo !empty($live_state['highest_bidder_name']) ? htmlspecialchars($live_state['highest_bidder_name']) : 'N/A'; ?>
                                    </span>
                                </div>
                            </div>

                            <!-- UNSOLD OVERLAY BADGE -->
                            <div id="unsold-badge-div" class="unsold-badge-container" style="display: <?php echo $is_player_unsold ? 'flex' : 'none'; ?>; align-items: center; gap: 12px; background: transparent; border: none; box-shadow: none; padding: 0;">
                                <div style="background: linear-gradient(135deg, #e74c3c 0%, #c0392b 100%); color: #ffffff; font-weight: 900; font-size: 16px; letter-spacing: 1.5px; text-transform: uppercase; padding: 6px 16px; border-radius: 20px; border: 2px solid #ffffff; box-shadow: 0 0 15px rgba(231, 76, 60, 0.8); position: relative; flex-shrink: 0;">
                                    <span>UNSOLD</span>
                                </div>
                                <div style="display: flex; flex-direction: column; align-items: flex-start; text-align: left;">
                                    <span style="font-size: 10px; text-transform: uppercase; color: #ffffff; font-weight: 800; letter-spacing: 0.5px;">BASE PRICE</span>
                                    <span id="unsold-price-val" style="font-size: 20px; font-weight: 800; color: #fda4af; line-height: 1.1;">
                                        <?php echo moneyFormatIndia($live_state['base_price'] ?? 0); ?>
                                    </span>
                                    <span style="font-size: 11px; font-weight: 800; color: #fda4af; margin-top: 2px; text-transform: uppercase;">
                                        NO BIDS RECEIVED
                                    </span>
                                </div>
                            </div>
                        </div>

                    </div>
                </div>

<!-- RIGHT SIDEBAR: QUICK TEAMS PANEL -->
<div style="display: flex; flex-direction: column; gap: 10px; height: 100%; margin-top: 20px; min-width: 0; margin-left: -60px;">
    <div id="teams-live-cards-container" style="display: grid; grid-template-columns: 1fr 1fr; grid-auto-rows: 120px; align-content: start; gap: 10px; height: 510px; overflow: hidden; padding-right: 2px;">
        <?php foreach ($teams as $t): 
            $t_id = $t['id'];
            $m = $live_metrics[$t_id] ?? [];
            $bal = $m['live_purse'] ?? (float)$t['remaining_purse'];
            $max_bid = $m['max_bid_allowed'] ?? 0.00;
            
            $p_count_stmt = $pdo->prepare("SELECT COUNT(*) FROM players WHERE team_id = ? AND auction_id = ? AND LOWER(TRIM(status)) = 'sold'");
            $p_count_stmt->execute([$t_id, $auction_id]);
            $b_count = (int)$p_count_stmt->fetchColumn();
            
            $is_active_bidder = ($has_active_player && !$is_player_unsold && (int)($live_state['current_highest_bidder_team_id'] ?? 0) === (int)$t_id);
            $t_logo_src = prependUploads($t['team_logo'] ?? '', 'Bombay Gymkhana Logo.png');
        ?>
        <div class="team-card" id="sidebar-team-card-<?php echo $t_id; ?>" style="background: <?php echo $is_active_bidder ? '#081268' : 'var(--panel)'; ?>; border: <?php echo $is_active_bidder ? '2px solid #27ae60' : '1px solid var(--border)'; ?>; border-radius: 12px; padding: 6px 8px;">
            <div style="display: flex; align-items: center; border-bottom: 1px solid rgba(10, 116, 222, 0.4); padding-bottom: 4px; gap: 8px; min-width: 0;">
                
                <!-- Left Side: Logo Container -->
                <div style="width: 70px; height: 70px; flex-shrink: 0; border-radius: 8px; overflow: hidden; background: #ffffff; display: flex; align-items: center; justify-content: center; padding: 2px;">
                    <img src="<?php echo htmlspecialchars($t_logo_src); ?>" alt="logo" style="width: 100%; height: 100%; object-fit: contain; transform: scale(1.08);">
                </div>

                <!-- Right Side: Centered Team Name & Centered Badge Below It -->
                <div style="display: flex; flex-direction: column; justify-content: space-between; align-items: center; flex-grow: 1; min-width: 0; gap: 6px; text-align: center; height: 70px;">
                    <span class="team-title-text" style="white-space: normal; word-break: normal; overflow-wrap: break-word; min-width: 0; line-height: 1.2; font-weight: 700; color: #ffffff; width: 100%;margin-top: 10px;margin-right: 10px;">
                        <?php echo htmlspecialchars($t['team_name']); ?>
                    </span>
                    <div style="display: flex; justify-content: center; width: 100%;margin-left: 60px;">
                        <span class="team-count-badge"><?php echo $b_count; ?> / <?php echo $live_state['max_players_per_team'] ?? 12; ?></span>
                    </div>
                </div>

            </div>
            
            <div style="font-size: 10px; display: flex; justify-content: space-between; align-items: center; margin-top: 3px; font-weight: 800; gap: 2px; min-width: 0;">
                <span style="color: #ffb45b; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">MAX: <span class="team-max-bid" style="color: #ffffff;"><?php echo moneyFormatIndia($max_bid); ?></span></span>
                <span style="color: #ffb45b; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; text-align: right;">BAL: <span class="team-bal-val" style="color: #ffffff;"><?php echo moneyFormatIndia($bal); ?></span></span>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <div id="teams-page-indicator" style="text-align: center; color: #ffb45b; font-size: 11px; font-weight: 800; letter-spacing: .6px; min-height: 16px;"></div>
                    <div style="display: flex; justify-content: space-around; align-items: center; background: var(--panel); border: 1px solid var(--border); border-radius: 8px; padding: 10px; font-size: 12px; box-shadow: 0 2px 6px rgba(0,0,0,0.05);">
                        <div style="color: #ffffff; font-weight: 700;">PLAYERS: <span id="player-count" style="color: #86efac; font-weight: 700;">0 / 0</span></div>
                        <div style="color: #ffffff; font-weight: 700;">UNSOLD: <span id="unsold-count" style="color: #fda4af; font-weight: 700;">0</span></div>
                    </div>
                </div>

            </div>
        </div>

        <!-- 2. SQUADS SECTION -->
        <div id="sec-1" class="view-panel full-screen-data-view" style="background: var(--panel); border: 1px solid var(--border); border-radius: 12px; padding: 20px;">
            <h3 style="color: #ffb45b; margin: 0 0 15px 0; font-size: 22px; font-weight: 900; text-transform: uppercase;">Team Squads Overview</h3>
            <div id="squads-container" style="display: grid; grid-template-columns: repeat(2, 1fr); gap: 20px; max-height: 75vh; overflow-y: auto;"></div>
        </div>

        <!-- 3. SOLD PLAYERS SECTION -->
        <div id="sec-2" class="view-panel full-screen-data-view" style="background: var(--panel); border: 1px solid var(--border); border-radius: 12px; padding: 20px;">
            <h3 style="color: #86efac; margin: 0 0 15px 0; font-size: 22px; font-weight: 900; text-transform: uppercase;">Sold Players Catalog</h3>
            <div id="sold-container" class="player-cards-grid"></div>
        </div>

        <!-- 4. UNSOLD PLAYERS SECTION -->
        <div id="sec-3" class="view-panel full-screen-data-view" style="background: var(--panel); border: 1px solid var(--border); border-radius: 10px; padding: 20px;">
            <h3 style="color: #fda4af; margin: 0 0 15px 0; font-size: 22px; font-weight: 900; text-transform: uppercase;">Unsold Players Pool</h3>
            <div id="unsold-container" class="player-cards-grid"></div>
        </div>

        <!-- 5. UPCOMING PLAYERS SECTION -->
        <div id="sec-4" class="view-panel full-screen-data-view" style="background: var(--panel); border: 1px solid var(--border); border-radius: 10px; padding: 20px;">
            <h3 style="color: #ffb45b; margin: 0 0 15px 0; font-size: 22px; font-weight: 900; text-transform: uppercase;">Upcoming Players Pool</h3>
            <div id="upcoming-container" class="player-cards-grid"></div>
        </div>

        <!-- 6. TEAM POINTS SECTION -->
        <div id="sec-5" class="view-panel" style="background: var(--panel); border: 1px solid var(--border); border-radius: 10px; padding: 20px;">
            <h3 style="color: #ffb45b; margin: 0 0 15px 0; font-size: 22px; font-weight: 900; text-transform: uppercase;">Team Standings & Purse Summary</h3>
            <div id="points-container" style="display: grid; grid-template-columns: repeat(2, 1fr); gap: 15px;"></div>
        </div>

        <!-- 7. MAX BID CAPACITY SECTION -->
        <div id="sec-6" class="view-panel" style="background: var(--panel); border: 1px solid var(--border); border-radius: 12px; padding: 20px;">
            <h3 style="color: #ffb45b; margin: 0 0 15px 0; font-size: 22px; font-weight: 900; text-transform: uppercase;">Maximum Bid Capacity & Financial Matrix</h3>
            <div id="max-bids-container" style="display: grid; grid-template-columns: repeat(2, 1fr); gap: 18px;"></div>
        </div>

        <!-- 8. BID HISTORY SECTION -->
        <div id="sec-7" class="view-panel full-screen-data-view" style="background: var(--panel); border: 1px solid var(--border); border-radius: 10px; padding: 20px;">
            <h3 style="color: #ffb45b; margin: 0 0 15px 0; font-size: 22px; font-weight: 900; text-transform: uppercase;">Live Transaction & Auction Feed Log</h3>
            <div id="history-container" style="display: flex; flex-direction: column; gap: 10px; max-height: 75vh; overflow-y: auto;"></div>
        </div>

        <!-- 9. TOURNAMENT LOGO FULLSCREEN SECTION -->
        <div id="sec-8" class="view-panel" style="background: var(--panel); border: 1px solid var(--border); border-radius: 12px; padding: 20px; height: 80vh; width: 100%; align-items: center; justify-content: center;">
            <div style="width: 100%; height: 100%; display: flex; align-items: center; justify-content: center; padding: 10px;">
                <img id="full-tournament-logo" src="<?php echo htmlspecialchars($auction_logo_url); ?>" alt="Tournament Logo Fullscreen" style="max-width: 100%; max-height: 100%; object-fit: contain;">
            </div>
        </div>

    </div>

    <!-- SCRIPT ENGINE -->
    <script>
        // Align the actual photo frame and details panel, including after live updates.
        function alignPlayerDetails() {
            const stage = document.getElementById('center-stage-container');
            const photo = document.getElementById('p-img');
            const panel = document.getElementById('right-detail-card');
            if (!stage || !photo || !panel || !stage.offsetWidth || !panel.offsetHeight) return;
            if (getComputedStyle(stage).flexDirection === 'column') {
                panel.style.marginTop = '0px';
                return;
            }
            const stageRect = stage.getBoundingClientRect();
            const photoRect = photo.parentElement.getBoundingClientRect();
            const panelRect = panel.getBoundingClientRect();
            const scale = stageRect.width / stage.offsetWidth || 1;
            const top = (photoRect.top + photoRect.height / 2 - stageRect.top - panelRect.height / 2) / scale;
            const margin = `${top}px`;
            if (panel.style.marginTop !== margin) panel.style.marginTop = margin;
        }

        function formatVenueDescription(description) {
            return String(description || '').trim()
                .replace(/\s*\|\s*/g, '\n')
                .replace(/[^\S\r\n]+(?=Last\s+Season\b)/gi, '\n');
        }

        const auctionId = <?php echo $auction_id; ?>;
        const defaultBannerColor = <?php echo json_encode($default_banner_color); ?>;
        const defaultBackgroundImage = <?php echo json_encode($default_background_image); ?>;
        let fullPlayersList = <?php echo json_encode(utf8ize($all_players)) ?: '[]'; ?>;
        let initialUpdatesFeed = <?php echo json_encode(utf8ize($initial_formatted_feed)) ?: '[]'; ?>;
        let sponsorLogosList = <?php echo json_encode(utf8ize($live_state['sponsor_logos_list'] ?? [])) ?: '[]'; ?>;
        let logoSlideIndex = 0;
        let logoSlideTimer = null;
        const totalSections = 9;
        let currentSectionIdx = 0;
        let activePlayerId = <?php echo $has_active_player ? (int)($live_state['current_player_id'] ?? 0) : 0; ?>;
        let flowerInterval = null;

        function getValidImg(path, defaultImg) {
            if (!path || String(path).trim() === '') return defaultImg ? '/uploads/' + defaultImg : '';
            let clean = String(path).trim();
            if (clean.startsWith('http://') || clean.startsWith('https://')) return clean;
            clean = clean.replace(/^\/+/, '');
            if (clean.startsWith('uploads/')) return '/' + clean;
            return '/uploads/' + clean;
        }

        function runSponsorLogosSlideshow(logos) {
            const container = document.getElementById('sponsor-logos-header-wrap');
            if (!container) return;

            if (!logos || logos.length === 0) {
                container.innerHTML = '<img id="sponsor-logo-slide-img" src="BG_Logo.pdf.png" alt="Sponsor Logo" style="height: 45px; width: auto; object-fit: contain;" onerror="this.style.display=\'none\'">';
                return;
            }

            if (logoSlideTimer) clearInterval(logoSlideTimer);

            logoSlideIndex = 0;
            container.innerHTML = `<img id="sponsor-logo-slide-img" src="${logos[0]}" alt="Sponsor Logo" style="height: 45px; width: auto; object-fit: contain; transition: opacity 0.5s ease;">`;

            if (logos.length > 1) {
                logoSlideTimer = setInterval(() => {
                    logoSlideIndex = (logoSlideIndex + 1) % logos.length;
                    const imgElem = document.getElementById('sponsor-logo-slide-img');
                    if (imgElem) {
                        imgElem.style.opacity = '0.2';
                        setTimeout(() => {
                            imgElem.src = logos[logoSlideIndex];
                            imgElem.style.opacity = '1';
                        }, 250);
                    }
                }, 3500);
            }
        }

        function formatIndian(num) {
            if (num === null || num === undefined || num === '') return '0';
            num = parseFloat(num); if (isNaN(num)) return '0';
            let isNegative = num < 0;
            let abs = Math.abs(num);
            let formatted = '';

            if (abs >= 10000000) formatted = (abs / 10000000).toFixed(2).replace(/\.00$/, '') + ' cr';
            else if (abs >= 100000) formatted = (abs / 100000).toFixed(2).replace(/\.00$/, '') + ' lac';
            else if (abs >= 1000) formatted = (abs / 1000).toFixed(2).replace(/\.00$/, '') + ' k';
            else formatted = abs.toString();

            return (isNegative ? '-' : '') + formatted;
        }
 function triggerFlowerAnimation() {
            const container = document.getElementById('flower-splash-box');
            if (!container) return;
            container.innerHTML = '';

             const flowers = ['🌸', '🌹', '🌺', '🌻', '🌼', '🌷'];
            for (let i = 0; i < 12; i++) {
                const petal = document.createElement('span');
                petal.className = 'flower-petal';
                petal.innerText = flowers[Math.floor(Math.random() * flowers.length)];
                
                const dx = (Math.random() - 0.5) * 140 + 'px';
                const dy = (Math.random() - 0.5) * 120 + 'px';
                petal.style.setProperty('--dx', dx);
                petal.style.setProperty('--dy', dy);
                petal.style.left = '50%';
                petal.style.top = '50%';
                petal.style.animationDelay = (Math.random() * 0.4) + 's';
                
                container.appendChild(petal);
            }
        }

        function showSoldBadge() {
            const badge = document.getElementById('sold-badge-div');
            const unsoldBadge = document.getElementById('unsold-badge-div');
            const bidInfo = document.getElementById('live-bid-info-container');
            if (bidInfo) bidInfo.style.display = 'none';
            if (unsoldBadge) unsoldBadge.style.display = 'none';
            if (badge) {
                badge.style.display = 'flex';
                if (!flowerInterval) {
                    triggerFlowerAnimation();
                    flowerInterval = setInterval(triggerFlowerAnimation, 1800);
                }
            }
        }

        function showUnsoldBadge() {
            const badge = document.getElementById('sold-badge-div');
            const unsoldBadge = document.getElementById('unsold-badge-div');
            const bidInfo = document.getElementById('live-bid-info-container');
            if (bidInfo) bidInfo.style.display = 'none';
            if (badge) badge.style.display = 'none';
            if (flowerInterval) {
                clearInterval(flowerInterval);
                flowerInterval = null;
            }
            if (unsoldBadge) unsoldBadge.style.display = 'flex';
        }

        function hideStatusBadges() {
            const badge = document.getElementById('sold-badge-div');
            const unsoldBadge = document.getElementById('unsold-badge-div');
            const bidInfo = document.getElementById('live-bid-info-container');
            if (badge) badge.style.display = 'none';
            if (unsoldBadge) unsoldBadge.style.display = 'none';
            if (flowerInterval) {
                clearInterval(flowerInterval);
                flowerInterval = null;
            }
            if (bidInfo) bidInfo.style.display = 'flex';
        }

        function switchSection(index) {
            currentSectionIdx = (index + totalSections) % totalSections;
            document.querySelectorAll('.view-panel').forEach((panel, idx) => {
                panel.classList.toggle('active-view', idx === currentSectionIdx);
            });
        }

        document.addEventListener('keydown', (e) => {
            if (e.ctrlKey || e.altKey || e.metaKey || document.activeElement.isContentEditable ||
                ['INPUT', 'TEXTAREA', 'SELECT'].includes(document.activeElement.tagName)) return;
            if (/^[1-9]$/.test(e.key)) {
                switchSection(Number(e.key) - 1);
                e.preventDefault();
            } else if (currentSectionIdx === 1 && (e.key === 'ArrowRight' || e.key === 'ArrowLeft')) {
                changeSquadTeam(e.key === 'ArrowRight' ? 1 : -1);
                e.preventDefault();
            }
        });

        function pollState() {
            fetch(`?auction_id=${auctionId}&ajax_poll=1&_t=${Date.now()}`)
                .then(res => res.json())
                .then(data => {
                    if (data.success && data.state) {
                        updateVenueDisplay(data.state, data.teams, data.all_players, data.updates_feed);
                    }
                })
                .catch(err => console.error("Poll Error:", err));
        }

        function updateVenueDisplay(state, teams, allPlayers, updatesFeed) {
            // Dynamic theme update
            const configuredColor = String(state.banner_color || '').trim();
            const bannerColor = /^#[0-9a-f]{6}$/i.test(configuredColor) ? configuredColor : defaultBannerColor;
            const backgroundImage = String(state.bg_img || '').trim() || defaultBackgroundImage;
            const appBody = document.getElementById('app-body');
            const appHeader = document.getElementById('app-header');
            if (appBody) appBody.style.backgroundImage = `url(${JSON.stringify(backgroundImage)})`;
            if (appHeader) appHeader.style.background = bannerColor;

            const preliveBox = document.getElementById('prelive-stage-container');
            const activeBox = document.getElementById('active-stage-container');
            const hasPlayer = state && state.current_player_id && state.player_name;

            if (!hasPlayer) {
                if (preliveBox) preliveBox.style.display = 'flex';
                if (activeBox) activeBox.style.display = 'none';

                if (state && state.auction_logo) {
                    const logoImg = document.getElementById('prelive-auction-logo-img');
                    if (logoImg) logoImg.src = getValidImg(state.auction_logo, 'Bombay Gymkhana Logo.png');
                }
                activePlayerId = 0;
            } else {
                if (preliveBox) preliveBox.style.display = 'none';
                if (activeBox) activeBox.style.display = 'flex';

                const playerStatus = String(state.player_status || '').toLowerCase().trim();

                if (playerStatus === 'sold') {
                    showSoldBadge();
                    const soldPriceElem = document.getElementById('sold-price-val');
                    const soldTeamElem = document.getElementById('sold-team-name-val');
                    if (soldPriceElem) soldPriceElem.innerText = formatIndian(state.current_highest_bid || state.current_price || 0);
                    if (soldTeamElem) soldTeamElem.innerText = state.highest_bidder_name || 'N/A';
                } else if (playerStatus === 'unsold') {
                    showUnsoldBadge();
                    const unsoldPriceElem = document.getElementById('unsold-price-val');
                    if (unsoldPriceElem) unsoldPriceElem.innerText = formatIndian(state.base_price || 0);
                } else {
                    hideStatusBadges();
                }

                if (activePlayerId !== parseInt(state.current_player_id)) {
                    activePlayerId = parseInt(state.current_player_id);
                    const mainCard = document.getElementById('main-player-card');
                    if (mainCard) {
                        mainCard.classList.remove('animate-swipe');
                        void mainCard.offsetWidth;
                        mainCard.classList.add('animate-swipe');
                    }
                }

                document.getElementById('p-name').innerText = state.player_name || 'NO ACTIVE PLAYER';
                document.getElementById('p-id').innerText = '#' + (state.current_player_id || '-');
                document.getElementById('p-category').innerText = state.category || 'WAITING';
                document.getElementById('p-base').innerText = state.base_price ? formatIndian(state.base_price) : '-';
                
                if (state.pic) document.getElementById('p-img').src = getValidImg(state.pic, 'player.jpg');

                document.getElementById('current-bid-val').innerText = formatIndian(state.current_highest_bid);
                document.getElementById('highest-bidder-name-val').innerText = state.highest_bidder_name || 'OPENING PRICE';

                if (state.highest_bidder_logo && playerStatus !== 'unsold') {
                    document.getElementById('leading-team-logo').src = getValidImg(state.highest_bidder_logo, 'Bombay Gymkhana Logo.png');
                } else {
                    document.getElementById('leading-team-logo').src = getValidImg(state.auction_logo, 'Bombay Gymkhana Logo.png');
                }

                // Update right detail card (Description, Note, Skill 1, Skill 2 all together - same logic as index.php)
                // NOTE: left-detail-card stays permanently hidden (matches index.php), so it is never toggled here.
                const hasDescription = !!(state.description && state.description.trim() !== '');
                const hasNote = !!(state.notes && state.notes.trim() !== '');
                const hasSkills = !!(state.skills && state.skills.trim() !== '');
                const hasSkills2 = !!(state.skills2 && state.skills2.trim() !== '');
                const hasPlayerDetails = hasDescription || hasNote || hasSkills || hasSkills2;

                document.getElementById('right-detail-card').style.display = hasPlayerDetails ? 'flex' : 'none';
                document.getElementById('center-stage-container').classList.toggle('no-player-details', !hasPlayerDetails);

                if (hasDescription) {
                    document.getElementById('p-desc').textContent = formatVenueDescription(state.description);
                    document.getElementById('description-section').style.display = 'block';
                } else {
                    document.getElementById('description-section').style.display = 'none';
                }

                if (hasNote) {
                    document.getElementById('p-note').innerText = state.notes;
                    document.getElementById('note-section-right').style.display = 'block';
                } else {
                    document.getElementById('note-section-right').style.display = 'none';
                }

                if (hasSkills) {
                    document.getElementById('p-skills').innerText = state.skills;
                    document.getElementById('skill1-section').style.display = 'block';
                } else {
                    document.getElementById('skill1-section').style.display = 'none';
                }

                if (hasSkills2) {
                    document.getElementById('p-skills2').innerText = state.skills2;
                    document.getElementById('skill2-section').style.display = 'block';
                } else {
                    document.getElementById('skill2-section').style.display = 'none';
                }

               // Update age and gender - same layout behavior as index4
            document.getElementById('profile-age-field').style.display = state.age ? 'block' : 'none';
            document.getElementById('p-age').innerText = state.age ? state.age + ' Yrs' : '-';

            document.getElementById('profile-gender-field').style.display = state.gender ? 'block' : 'none';
            document.getElementById('p-gender').innerText = state.gender || '-';
            }

            if (state && state.auction_logo) {
                document.getElementById('auction-logo-img').src = getValidImg(state.auction_logo, 'Bombay Gymkhana Logo.png');
            }

            // Sponsor Banner Update
            const bannerWrap = document.getElementById('sponsor-banner-wrap');
            const bannerImg = document.getElementById('sponsor-banner-img');
            if (state && state.sponsor_banner && state.sponsor_banner.trim() !== '') {
                if (bannerImg) bannerImg.src = state.sponsor_banner;
                if (bannerWrap) bannerWrap.style.display = 'flex';
            } else if (bannerWrap) {
                bannerWrap.style.display = 'none';
            }

            // Sponsor Logos Slideshow Update
            if (state && state.sponsor_logos_list) {
                if (JSON.stringify(state.sponsor_logos_list) !== JSON.stringify(sponsorLogosList)) {
                    sponsorLogosList = state.sponsor_logos_list || [];
                    runSponsorLogosSlideshow(sponsorLogosList);
                }
            }

            // Live Update Player Grids
            const plist = (allPlayers && Array.isArray(allPlayers)) ? allPlayers : (fullPlayersList || []);
            renderPlayerCardsGrid('sold-container', plist.filter(p => (p.status || '').trim().toLowerCase() === 'sold'), 'sold');
            renderPlayerCardsGrid('unsold-container', plist.filter(p => (p.status || '').trim().toLowerCase() === 'unsold'), 'unsold');
            renderPlayerCardsGrid('upcoming-container', plist.filter(p => (p.status || '').trim().toLowerCase() !== 'sold' && (p.status || '').trim().toLowerCase() !== 'unsold'), 'upcoming');

            // Live Update Feed Log
            if (updatesFeed && Array.isArray(updatesFeed)) {
                renderHistory(updatesFeed);
            }

            if (teams) {
                renderSquads(teams);
                renderPoints(teams);
                renderMaxBids(teams);
                if (state.current_highest_bidder_team_id && String(state.player_status || '').toLowerCase().trim() !== 'unsold') {
                    promoteSidebarTeam(state.current_highest_bidder_team_id);
                }

                for (const tId in teams) {
                    const tm = teams[tId];
                    const card = document.getElementById(`sidebar-team-card-${tId}`);
                    if (card) {
                        card.querySelector('.team-max-bid').innerText = formatIndian(tm.max_bid);
                        card.querySelector('.team-bal-val').innerText = formatIndian(tm.balance);
                        card.querySelector('.team-count-badge').innerText = tm.count_str;

                        const isUnsold = String(state.player_status || '').toLowerCase().trim() === 'unsold';
                        if (!isUnsold && state.current_highest_bidder_team_id && parseInt(state.current_highest_bidder_team_id) === parseInt(tId) && state.current_player_id) {
                            card.style.background = '#542380';
                            card.style.border = '2px solid #27ae60';
                        } else {
                            card.style.background = 'var(--panel)';
                            card.style.border = '1px solid var(--border)';
                        }
                    }
                }
            }
        }

        let latestSquadTeams = {};
        let selectedSquadTeamId = null;
        function changeSquadTeam(direction) {
            const teams = Object.values(latestSquadTeams).sort((a, b) => a.name.localeCompare(b.name));
            if (!teams.length) return;
            const index = Math.max(0, teams.findIndex(t => String(t.id) === String(selectedSquadTeamId)));
            selectedSquadTeamId = teams[(index + direction + teams.length) % teams.length].id;
            renderSquads(latestSquadTeams);
        }
        window.addEventListener('resize', () => renderSquads(latestSquadTeams));

        function renderSquads(teamsObj) {
            const container = document.getElementById('squads-container');
            if (!container || !teamsObj) return;

            const sortedTeams = Object.values(teamsObj).sort((a, b) => a.name.localeCompare(b.name));

            latestSquadTeams = teamsObj;
            if (!sortedTeams.length) {
                container.innerHTML = '<div style="color: #ffb45b; padding: 20px;">No teams available.</div>';
                return;
            }
            let selectedIndex = sortedTeams.findIndex(t => String(t.id) === String(selectedSquadTeamId));
            if (selectedIndex < 0) selectedIndex = 0;
            const selectedTeam = sortedTeams[selectedIndex];
            selectedSquadTeamId = selectedTeam.id;
            const columns = Math.max(1, Math.floor((window.innerWidth - 64) / 180));
            container.style.setProperty('--squad-columns', columns);
            container.style.setProperty('--squad-rows', Math.max(1, Math.ceil((selectedTeam.squad || []).length / columns)));
            container.innerHTML = [selectedTeam].map(t => `
                <div style="background: var(--card); border: 2px solid var(--border); border-radius: 14px; padding: 12px; display: flex; flex-direction: column; gap: 10px;">
                    <div style="display: flex; align-items: center; gap: 10px; border-bottom: 1.5px solid var(--border); padding-bottom: 8px;">
                        <div style="width: 48px; height: 48px; background: #ffffff; border-radius: 8px; padding: 2px; border: 2px solid #FFD700; flex-shrink: 0; display: flex; align-items: center; justify-content: center;">
                            <img src="${getValidImg(t.logo, 'Bombay Gymkhana Logo.png')}" style="max-width: 100%; max-height: 100%; object-fit: contain;">
                        </div>
                        <div>
                            <h4 style="margin: 0; color: #ffffff; font-size: 18px; font-weight: 900; text-transform: uppercase; line-height: 1.1;">${t.name}</h4>
                            <span style="font-size: 12px; color: #ffb45b; font-weight: 800;">SQUAD PLAYERS: ${t.count_str}</span>
                            <span style="color: #eee6f7; margin-left: 16px;">TEAM ${selectedIndex + 1} / ${sortedTeams.length}</span>
                        </div>
                    </div>
                    <div style="display: grid; grid-template-columns: repeat(3, 1fr); gap: 6px;">
                        ${t.squad && t.squad.length > 0 ? t.squad.map(p => `
                            <div style="background: linear-gradient(135deg, var(--panel) 0%, var(--border) 100%); border: 1.5px solid #FFD700; border-radius: 8px; padding: 4px 3px; display: flex; flex-direction: column; align-items: center; text-align: center; gap: 3px; width: 100%;">
                                <div style="width: 90%; height: 90px; border-radius: 6px; overflow: hidden; border: 1.5px solid #ffffff; background: #ffffff; flex-shrink: 0; display: flex; align-items: center; justify-content: center; margin: 0 auto;">
                                    <img src="${getValidImg(p.pic, 'player.jpg')}" style="width: 100%; height: 100%; object-fit: contain;">
                                </div>
                                <div style="width: 100%; padding: 0 2px;">
                                    <h5 style="margin: 0; color: #ffffff; font-size: 11px; font-weight: 900; text-transform: uppercase; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; line-height: 1.2;">${p.player_name}</h5>
                                    <span style="color: #ffb45b; font-size: 10px; font-weight: 800; text-transform: uppercase; display: block; line-height: 1.1; margin-top: 1px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">${p.category || '-'}</span>
                                    <span style="color: #86efac; font-size: 12px; font-weight: 900; display: block; line-height: 1.1; margin-top: 1px;">${formatIndian(p.current_price)}</span>
                                </div>
                            </div>
                        `).join('') : '<div style="grid-column: 1 / -1; color: #ded3ee; font-size: 12px; text-align: center; padding: 15px; font-weight: 700;">No players acquired yet.</div>'}
                    </div>
                </div>
            `).join('');
        }

        function renderPoints(teamsObj) {
            const container = document.getElementById('points-container');
            if (!container || !teamsObj) return;

            const sortedTeams = Object.values(teamsObj).sort((a, b) => a.name.localeCompare(b.name));

            container.innerHTML = sortedTeams.map(t => `
                <div style="background: var(--card); border: 2px solid var(--border); border-radius: 14px; padding: 20px; display: flex; align-items: center; justify-content: space-between;">
                    <div style="display: flex; align-items: center; gap: 18px;">
                        <div style="width: 75px; height: 75px; background: #ffffff; border-radius: 12px; padding: 6px; border: 3px solid #FFD700; flex-shrink: 0; display: flex; align-items: center; justify-content: center;">
                            <img src="${getValidImg(t.logo, 'Bombay Gymkhana Logo.png')}" style="max-width: 100%; max-height: 100%; object-fit: contain;">
                        </div>
                        <div>
                            <h4 style="margin: 0; color: #ffffff; font-size: 22px; font-weight: 900; text-transform: uppercase;">${t.name}</h4>
                            <span style="font-size: 14px; color: #ded3ee; font-weight: 800;">Squad Target: ${t.count_str}</span>
                        </div>
                    </div>
                    <div style="text-align: right;">
                        <span style="font-size: 12px; color: #ded3ee; font-weight: 900; text-transform: uppercase; display: block; letter-spacing: 0.8px;">REMAINING PURSE</span>
                        <span style="font-size: 28px; color: #86efac; font-weight: 900;">${formatIndian(t.balance)}</span>
                    </div>
                </div>
            `).join('');
        }

        function renderMaxBids(teamsObj) {
            const container = document.getElementById('max-bids-container');
            if (!container || !teamsObj) return;

            const sortedTeams = Object.values(teamsObj).sort((a, b) => a.name.localeCompare(b.name));

            container.innerHTML = sortedTeams.map(t => `
                <div style="background: var(--card); border: 2px solid var(--border); border-radius: 14px; padding: 20px; display: flex; align-items: center; justify-content: space-between; gap: 20px;">
                    <div style="display: flex; align-items: center; gap: 18px;">
                        <div style="width: 75px; height: 75px; background: #ffffff; border-radius: 12px; padding: 6px; border: 3px solid #FFD700; flex-shrink: 0; display: flex; align-items: center; justify-content: center;">
                            <img src="${getValidImg(t.logo, 'Bombay Gymkhana Logo.png')}" style="max-width: 100%; max-height: 100%; object-fit: contain;">
                        </div>
                        <div style="display: flex; flex-direction: column; gap: 4px;">
                            <h4 style="margin: 0; color: #ffffff; font-size: 22px; font-weight: 900; text-transform: uppercase;">${t.name}</h4>
                            <div style="display: flex; align-items: center; gap: 15px; font-size: 15px; font-weight: 800;">
                                <span style="color: #86efac;">REMAINING PURSE: <strong style="color: #ffffff; font-size: 18px;">${formatIndian(t.balance)}</strong></span>
                                <span style="color: #ffb45b;">PLAYERS: <strong style="color: #ffffff; font-size: 18px;">${t.count_str}</strong></span>
                            </div>
                        </div>
                    </div>
                    <div style="text-align: right; flex-shrink: 0;">
                        <span style="font-size: 12px; color: #ded3ee; font-weight: 900; text-transform: uppercase; display: block; letter-spacing: 0.8px;">MAX BID CAP</span>
                        <span style="font-size: 34px; color: #ffffff; font-weight: 900; font-family: monospace; line-height: 1.2;">${formatIndian(t.max_bid)}</span>
                    </div>
                </div>
            `).join('');
        }

        function renderPlayerCardsGrid(containerId, list, type) {
            const container = document.getElementById(containerId);
            if (!container) return;

            const safeList = Array.isArray(list) ? list : [];

            if (safeList.length === 0) {
                container.innerHTML = `<div style="grid-column: 1 / -1; text-align: center; color: #ffb45b; padding: 30px; font-weight: 800;">No players found for this section.</div>`;
                return;
            }

            container.innerHTML = safeList.map(p => {
                let badgeClass = 'status-upcoming';
                if (type === 'sold') badgeClass = 'status-sold';
                if (type === 'unsold') badgeClass = 'status-unsold';

                return `
                    <div class="player-mini-card">
                        <div class="player-card-img-wrap">
                            <img src="${getValidImg(p.full_pic || p.pic, 'player.jpg')}" alt="${p.player_name}">
                        </div>
                        <div style="display: flex; flex-direction: column; gap: 2px; flex-grow: 1;">
                            <div style="display: flex; justify-content: space-between; align-items: center;">
                                <span style="font-size: 11px; color: #ffb45b; font-weight: 900;">#${p.id}</span>
                                <span class="status-badge ${badgeClass}">${type.toUpperCase()}</span>
                            </div>
                            <h4 style="margin: 0; color: #ffffff; font-size: 15px; font-weight: 900; text-transform: uppercase;">${p.player_name}</h4>
                            <div style="font-size: 12px; color: #eee6f7; font-weight: 700;">
                                <span style="color:#ffb45b;">${p.category || '-'}</span> | <span>${p.age ? p.age + ' Yrs' : 'N/A'}</span>
                            </div>
                            ${type === 'sold' ? `
                                <div style="display: flex; align-items: center; gap: 6px; margin-top: 4px;">
                                    ${p.sold_team_logo ? `<img src="${getValidImg(p.sold_team_logo, 'Bombay Gymkhana Logo.png')}" style="width: 20px; height: 20px; object-fit: contain;">` : ''}
                                    <span style="font-size: 12px; color: #ffffff; font-weight: 800;">${p.sold_team_name || 'N/A'}</span>
                                    <span style="font-size: 12px; color: #86efac; font-weight: 900; margin-left: auto;">${formatIndian(p.current_price)}</span>
                                </div>` : `<div style="font-size: 12px; color: #86efac; font-weight: 900; margin-top: 2px;">BASE: <span style="color: #ffffff;">${formatIndian(p.base_price)}</span></div>`}
                        </div>
                    </div>`;
            }).join('');
        }

        function renderHistory(feedData = null) {
            const container = document.getElementById('history-container');
            if (!container) return;

            let historyData = Array.isArray(feedData) ? feedData : (initialUpdatesFeed || []);

            if (historyData.length === 0) {
                container.innerHTML = `<div style="text-align: center; color: #ffb45b; padding: 20px; font-weight: 800;">No transactions recorded yet.</div>`;
                return;
            }

            container.innerHTML = historyData.map(item => `
                <div class="update-feed-card ${item.status === 'SOLD' ? 'sold-type' : 'unsold-type'}">
                    <div style="display: flex; align-items: center; gap: 12px;">
                        ${item.status === 'SOLD' ? (item.team_logo ? `<img src="${getValidImg(item.team_logo, 'Bombay Gymkhana Logo.png')}" alt="Team logo" style="width: 32px; height: 32px; object-fit: contain; flex-shrink: 0;">` : '') : `<img src="${document.getElementById('auction-logo-img').src}" alt="Tournament logo" style="width: 32px; height: 32px; object-fit: contain; flex-shrink: 0;">`}
                        <div>
                            <span style="font-size: 15px; font-weight: 900; color: #ffffff; text-transform: uppercase;">${item.player_name}</span>
                            <div style="font-size: 13px; font-weight: 800; color: #ffb45b; margin-top: 2px;">
                                ${item.status === 'SOLD' ? `ACQUIRED BY ${item.team} FOR <span style="color: #86efac;">${item.price}</span>` : `PASSED UNSOLD AT BASE <span style="color: #fda4af;">${item.price}</span>`}
                            </div>
                        </div>
                    </div>
                    <span style="font-size: 11px; font-weight: 900; background: ${item.status === 'SOLD' ? '#27ae60' : '#e74c3c'}; color: #ffffff; padding: 4px 10px; border-radius: 4px;">${item.status}</span>
                </div>
            `).join('');
        }

        // Right sidebar: eight fixed slots. The current bidding team is promoted
        // to the first slot. Batches still rotate every four seconds.
        const sidebarTeamsLimit = 8;
        let sidebarTeamOrder = [];
        let sidebarTeamsPage = 0;
        let sidebarTeamsTimer = null;

        function initialiseSidebarTeams() {
            if (sidebarTeamOrder.length) return;
            sidebarTeamOrder = Array.from(document.querySelectorAll('#teams-live-cards-container .team-card'))
                .map(card => card.id.replace('sidebar-team-card-', ''));
            renderSidebarTeams();
            if (sidebarTeamOrder.length > sidebarTeamsLimit && !sidebarTeamsTimer) {
                sidebarTeamsTimer = setInterval(() => {
                    const pageCount = Math.ceil(sidebarTeamOrder.length / sidebarTeamsLimit);
                    sidebarTeamsPage = (sidebarTeamsPage + 1) % pageCount;
                    renderSidebarTeams();
                }, 4000);
            }
        }

        function renderSidebarTeams() {
            const container = document.getElementById('teams-live-cards-container');
            const indicator = document.getElementById('teams-page-indicator');
            if (!container) return;
            const cardsById = new Map(Array.from(container.querySelectorAll('.team-card')).map(card => [card.id.replace('sidebar-team-card-', ''), card]));
            sidebarTeamOrder.forEach(id => {
                const card = cardsById.get(String(id));
                if (card) container.appendChild(card);
            });
            const pageCount = Math.ceil(sidebarTeamOrder.length / sidebarTeamsLimit);
            if (sidebarTeamsPage >= pageCount) sidebarTeamsPage = 0;
            const start = sidebarTeamsPage * sidebarTeamsLimit;
            sidebarTeamOrder.forEach((id, index) => {
                const card = cardsById.get(String(id));
                if (card) card.style.display = index >= start && index < start + sidebarTeamsLimit ? 'flex' : 'none';
            });
            if (indicator) indicator.textContent = pageCount > 1 ? `TEAMS ${start + 1}–${Math.min(start + sidebarTeamsLimit, sidebarTeamOrder.length)} OF ${sidebarTeamOrder.length}` : '';
        }

        function promoteSidebarTeam(teamId) {
            initialiseSidebarTeams();
            const id = String(teamId);
            if (!sidebarTeamOrder.includes(id) || sidebarTeamOrder[0] === id) return;
            sidebarTeamOrder = [id, ...sidebarTeamOrder.filter(existingId => existingId !== id)];
            sidebarTeamsPage = 0;
            renderSidebarTeams();
        }

        window.addEventListener('DOMContentLoaded', function() {
            const safeInitialList = Array.isArray(fullPlayersList) ? fullPlayersList : [];
            renderPlayerCardsGrid('sold-container', safeInitialList.filter(p => (p.status || '').trim().toLowerCase() === 'sold'), 'sold');
            renderPlayerCardsGrid('unsold-container', safeInitialList.filter(p => (p.status || '').trim().toLowerCase() === 'unsold'), 'unsold');
            renderPlayerCardsGrid('upcoming-container', safeInitialList.filter(p => (p.status || '').trim().toLowerCase() !== 'sold' && (p.status || '').trim().toLowerCase() !== 'unsold'), 'upcoming');
            renderHistory();
            runSponsorLogosSlideshow(sponsorLogosList);
            initialiseSidebarTeams();

            <?php if ($is_player_sold): ?>
                showSoldBadge();
            <?php elseif ($is_player_unsold): ?>
                showUnsoldBadge();
            <?php endif; ?>

            const detailsObserver = new ResizeObserver(() => requestAnimationFrame(alignPlayerDetails));
            ['center-stage-container', 'right-detail-card', 'main-player-card'].forEach(id => {
                const element = document.getElementById(id);
                if (element) detailsObserver.observe(element);
            });
            document.getElementById('p-img').addEventListener('load', alignPlayerDetails);
            window.addEventListener('resize', alignPlayerDetails);
            requestAnimationFrame(alignPlayerDetails);
            pollState();
            setInterval(pollState, 2000);
        });
    </script>
</body>
</html>
