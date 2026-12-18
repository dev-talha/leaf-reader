<?php
declare(strict_types=1);
session_start();
$config = require dirname(__DIR__) . '/config.php';
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

if ($config['access_password'] !== '' && empty($_SESSION['authorized'])) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && hash_equals($config['access_password'], (string)($_POST['password'] ?? ''))) {
        session_regenerate_id(true);
        $_SESSION['authorized'] = true;
        header('Location: index.php');
        exit;
    }
    echo '<meta name="viewport" content="width=device-width"><link rel="stylesheet" href="assets/style.css"><main class="library"><h1>Leaf Reader</h1><form method="post"><label>Private library password <input type="password" name="password" required></label><button>Unlock</button></form></main>';
    exit;
}

$_SESSION['csrf'] ??= bin2hex(random_bytes(24));
$isAdmin = !empty($_SESSION['admin']) && $config['admin_password'] !== '';

try {
    $db = new PDO(
        'mysql:host=' . $config['host'] . ';dbname=' . $config['name'] . ';charset=utf8mb4',
        $config['user'],
        $config['password'],
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
} catch (Throwable $e) {
    http_response_code(503);
    exit('Database unavailable. Import schema.sql and configure config.php.');
}
$db->exec("SET time_zone = '+00:00'");

function run(string $sql, array $args = []): PDOStatement {
    global $db;
    $s = $db->prepare($sql);
    $s->execute($args);
    return $s;
}

function jsonOut($data): void {
    header('Content-Type: application/json');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function detectPdfPages(string $path): int {
    $size = (int)@filesize($path);
    if ($size <= 0) return 0;
    $fh = @fopen($path, 'rb');
    if (!$fh) return 0;
    if ($size <= 12 * 1024 * 1024) {
        $data = fread($fh, $size);
    } else {
        $head = fread($fh, 4 * 1024 * 1024);
        fseek($fh, -4 * 1024 * 1024, SEEK_END);
        $tail = fread($fh, 4 * 1024 * 1024);
        $data = ($head ?: '') . "\n" . ($tail ?: '');
    }
    fclose($fh);
    if ($data === false || $data === '') return 0;
    $maxCount = 0;
    if (preg_match_all('/<<[^<>]{0,4000}\/Type\s*\/Pages\b[^<>]{0,4000}>>/s', $data, $dicts)) {
        foreach ($dicts[0] as $dict) {
            if (preg_match('/\/Count\s+(\d+)/', $dict, $cm)) {
                $v = (int)$cm[1];
                if ($v > $maxCount && $v <= 50000) $maxCount = $v;
            }
        }
    }
    if ($maxCount > 0) return $maxCount;
    if (preg_match_all('/\/Type\s*\/Page\b(?!s)/', $data, $m2)) {
        return count($m2[0]);
    }
    return 0;
}

function saveUploadedPdf(?array $file): string {
    if (!$file || $file['error'] !== UPLOAD_ERR_OK || $file['size'] > 100 * 1024 * 1024) {
        throw new RuntimeException('Choose a valid PDF up to 100 MB.');
    }
    if ((new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) !== 'application/pdf' || file_get_contents($file['tmp_name'], false, null, 0, 5) !== '%PDF-') {
        throw new RuntimeException('Only PDF files are accepted.');
    }
    $name = bin2hex(random_bytes(16)) . '.pdf';
    $dest = dirname(__DIR__) . '/storage/' . $name;
    if (!move_uploaded_file($file['tmp_name'], $dest)) {
        throw new RuntimeException('Storage is not writable.');
    }
    return $name;
}

function saveUploadedCover(?array $file): ?string {
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($file['error'] !== UPLOAD_ERR_OK || $file['size'] > 5 * 1024 * 1024) {
        throw new RuntimeException('Cover image must be a JPG, PNG, or WebP up to 5 MB.');
    }
    $coverMime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $extMap = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($extMap[$coverMime])) {
        throw new RuntimeException('Cover image must be JPG, PNG, or WebP.');
    }
    $coverDir = dirname(__DIR__) . '/storage/covers';
    if (!is_dir($coverDir) && !@mkdir($coverDir, 0775, true)) {
        throw new RuntimeException('Cover storage is not writable.');
    }
    $coverName = bin2hex(random_bytes(16)) . '.' . $extMap[$coverMime];
    $coverDest = $coverDir . '/' . $coverName;
    if (!move_uploaded_file($file['tmp_name'], $coverDest)) {
        throw new RuntimeException('Cover storage is not writable.');
    }
    return $coverName;
}

$id = max(0, (int)($_GET['book'] ?? 0));
$action = (string)($_GET['action'] ?? '');
$book = $id ? run('SELECT * FROM books WHERE id=?', [$id])->fetch() : null;

if ($action === 'pdf') {
    if (!$book) { http_response_code(404); exit; }
    $path = dirname(__DIR__) . '/storage/' . basename($book['filename']);
    if (!is_file($path)) { http_response_code(404); exit; }
    session_write_close();
    header('Content-Type: application/pdf');
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}

if ($action === 'cover') {
    if (!$book || empty($book['cover_filename'])) { http_response_code(404); exit; }
    $path = dirname(__DIR__) . '/storage/covers/' . basename((string)$book['cover_filename']);
    if (!is_file($path)) { http_response_code(404); exit; }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path) ?: 'image/png';
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) { http_response_code(404); exit; }
    session_write_close();
    header('Content-Type: ' . $mime);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: public, max-age=86400');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}

$error = '';
$editError = '';
$loginError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $isJsonAction = in_array($action, ['save', 'bookmark'], true);
    $data = $isJsonAction ? json_decode(file_get_contents('php://input'), true) : $_POST;
    if (!is_array($data) || !hash_equals($_SESSION['csrf'], (string)($data['csrf'] ?? ''))) {
        http_response_code(403);
        exit('Invalid request');
    }

    if ($action === 'login') {
        $pass = (string)($_POST['password'] ?? '');
        if ($config['admin_password'] !== '' && hash_equals($config['admin_password'], $pass)) {
            session_regenerate_id(true);
            $_SESSION['admin'] = true;
            header('Location: index.php');
            exit;
        }
        $loginError = 'Incorrect admin password.';
    } elseif ($action === 'logout') {
        unset($_SESSION['admin']);
        session_regenerate_id(true);
        header('Location: index.php');
        exit;
    } elseif ($isJsonAction) {
        if (!$book) { http_response_code(404); exit; }
        $page = max(1, min(100000, (int)($data['page'] ?? 1)));
        if ($book['pages']) $page = min($page, (int)$book['pages']);
        if ($action === 'save') {
            $settings = $data['settings'] ?? [];
            if (!is_array($settings) || strlen(json_encode($settings)) > 4000) { http_response_code(400); exit; }
            $total = max(1, min(100000, (int)($data['total'] ?? 1)));
            $page = min($page, $total);
            $old = run('SELECT page FROM progress WHERE book_id=?', [$id])->fetchColumn();
            run('UPDATE books SET pages=? WHERE id=?', [$total, $id]);
            run('INSERT INTO progress(book_id,page,settings) VALUES(?,?,?) ON DUPLICATE KEY UPDATE page=VALUES(page),settings=VALUES(settings)', [$id, $page, json_encode($settings)]);
            if ((int)$old !== $page) run('INSERT INTO reading_history(book_id,page) VALUES(?,?)', [$id, $page]);
            jsonOut(['ok' => true]);
        }
        if ($action === 'bookmark') {
            if (run('SELECT 1 FROM bookmarks WHERE book_id=? AND page=?', [$id, $page])->fetchColumn()) {
                run('DELETE FROM bookmarks WHERE book_id=? AND page=?', [$id, $page]);
            } else {
                run('INSERT INTO bookmarks(book_id,page) VALUES(?,?)', [$id, $page]);
            }
            jsonOut(run('SELECT page FROM bookmarks WHERE book_id=? ORDER BY page', [$id])->fetchAll(PDO::FETCH_COLUMN));
        }
        http_response_code(404);
        exit;
    } elseif ($action === 'edit') {
        if (!$isAdmin) { http_response_code(403); exit('Admin login required to edit books.'); }
        $newPdf = '';
        $newCover = null;
        try {
            $editId = max(0, (int)($_POST['book_id'] ?? 0));
            $target = $editId ? run('SELECT * FROM books WHERE id=?', [$editId])->fetch() : null;
            if (!$target) throw new RuntimeException('Book not found.');

            $title = trim((string)($_POST['title'] ?? ''));
            $author = trim((string)($_POST['author'] ?? ''));
            $pages = max(0, min(50000, (int)($_POST['pages'] ?? 0)));
            if ($title === '' || strlen($title) > 750 || strlen($author) > 750) {
                throw new RuntimeException('Please enter a valid book title.');
            }

            $pdfFile = $_FILES['pdf'] ?? null;
            if ($pdfFile && ($pdfFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $newPdf = saveUploadedPdf($pdfFile);
                if ($pages <= 0) {
                    $pages = detectPdfPages(dirname(__DIR__) . '/storage/' . $newPdf);
                }
            }
            $finalPdf = $newPdf !== '' ? $newPdf : (string)$target['filename'];

            $newCover = saveUploadedCover($_FILES['cover'] ?? null);
            $removeCover = !empty($_POST['remove_cover']);
            $finalCover = $newCover !== null ? $newCover : ($removeCover ? null : ($target['cover_filename'] ?: null));

            run(
                'UPDATE books SET title=?, author=?, filename=?, cover_filename=?, pages=? WHERE id=?',
                [$title, $author, $finalPdf, $finalCover, $pages, $editId]
            );

            if ($newPdf !== '' && $target['filename'] !== $newPdf) {
                @unlink(dirname(__DIR__) . '/storage/' . basename((string)$target['filename']));
            }
            if (($newCover !== null || $removeCover) && !empty($target['cover_filename'])) {
                @unlink(dirname(__DIR__) . '/storage/covers/' . basename((string)$target['cover_filename']));
            }
            header('Location: index.php');
            exit;
        } catch (Throwable $e) {
            if ($newPdf !== '') @unlink(dirname(__DIR__) . '/storage/' . $newPdf);
            if ($newCover !== null) @unlink(dirname(__DIR__) . '/storage/covers/' . $newCover);
            $editError = $e instanceof PDOException ? 'Unable to update book.' : $e->getMessage();
        }
    } elseif ($action === 'delete') {
        if (!$isAdmin) { http_response_code(403); exit('Admin login required to delete books.'); }
        $delId = max(0, (int)($_POST['book_id'] ?? 0));
        $target = $delId ? run('SELECT * FROM books WHERE id=?', [$delId])->fetch() : null;
        if ($target) {
            run('DELETE FROM books WHERE id=?', [$delId]);
            @unlink(dirname(__DIR__) . '/storage/' . basename((string)$target['filename']));
            if (!empty($target['cover_filename'])) {
                @unlink(dirname(__DIR__) . '/storage/covers/' . basename((string)$target['cover_filename']));
            }
        }
        header('Location: index.php');
        exit;
    } else {
        if (!$isAdmin) {
            http_response_code(403);
            exit('Admin login required to add books.');
        }
        $name = '';
        $coverName = null;
        try {
            $title = trim((string)($_POST['title'] ?? ''));
            $author = trim((string)($_POST['author'] ?? ''));
            $pages = max(0, min(50000, (int)($_POST['pages'] ?? 0)));
            if ($title === '' || strlen($title) > 750 || strlen($author) > 750) {
                throw new RuntimeException('Enter a valid title.');
            }
            $name = saveUploadedPdf($_FILES['pdf'] ?? null);
            $coverName = saveUploadedCover($_FILES['cover'] ?? null);
            if ($pages <= 0) {
                $pages = detectPdfPages(dirname(__DIR__) . '/storage/' . $name);
            }
            run('INSERT INTO books(title,author,filename,cover_filename,pages) VALUES(?,?,?,?,?)', [$title, $author, $name, $coverName, $pages]);
            header('Location: index.php');
            exit;
        } catch (Throwable $e) {
            if ($name !== '') @unlink(dirname(__DIR__) . '/storage/' . $name);
            if ($coverName !== null) @unlink(dirname(__DIR__) . '/storage/covers/' . $coverName);
            $error = $e instanceof PDOException ? 'Unable to save book.' : $e->getMessage();
        }
    }
}

if ($id && !$book) { http_response_code(404); exit('Book not found'); }
$progress = $book ? run('SELECT * FROM progress WHERE book_id=?', [$id])->fetch() : null;
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Leaf Reader</title><link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link href="https://fonts.googleapis.com/css2?family=Hind+Siliguri:wght@400;500;600;700&family=Noto+Serif+Bengali:wght@400;600;700&display=swap" rel="stylesheet"><link rel="stylesheet" href="assets/style.css?v=<?=filemtime(__DIR__.'/assets/style.css')?>"></head><body class="<?=$book ? 'reader-body' : 'lib-body'?>">
<?php if (!$book): ?>
<?php
  $perPage = 20;
  $q = trim((string)($_GET['q'] ?? ''));
  $filter = (string)($_GET['filter'] ?? 'all');
  if (!in_array($filter, ['all', 'reading', 'finished'], true)) $filter = 'all';

  $statsRow = run('SELECT COUNT(*) AS cnt, COALESCE(SUM(p.page),0) AS read_pages FROM books b LEFT JOIN progress p ON b.id=p.book_id')->fetch();
  $totalLibraryBooks = (int)($statsRow['cnt'] ?? 0);
  $totalPagesRead = (int)($statsRow['read_pages'] ?? 0);

  $where = [];
  $params = [];
  if ($q !== '') {
      $where[] = '(b.title LIKE ? OR b.author LIKE ?)';
      $like = '%' . $q . '%';
      $params[] = $like;
      $params[] = $like;
  }
  if ($filter === 'reading') {
      $where[] = 'COALESCE(p.page,0) > 0 AND (b.pages = 0 OR p.page < b.pages)';
  } elseif ($filter === 'finished') {
      $where[] = 'b.pages > 0 AND COALESCE(p.page,0) >= b.pages';
  }
  $whereSql = $where ? (' WHERE ' . implode(' AND ', $where)) : '';

  $filteredCount = (int)run('SELECT COUNT(*) FROM books b LEFT JOIN progress p ON b.id=p.book_id' . $whereSql, $params)->fetchColumn();
  $totalPages = max(1, (int)ceil($filteredCount / $perPage));
  $curPageNum = max(1, min($totalPages, (int)($_GET['p'] ?? 1)));
  $offset = ($curPageNum - 1) * $perPage;

  $books = run(
      'SELECT b.*,p.page,p.updated_at FROM books b LEFT JOIN progress p ON b.id=p.book_id' .
      $whereSql . ' ORDER BY p.updated_at DESC,b.id DESC LIMIT ' . $perPage . ' OFFSET ' . $offset,
      $params
  )->fetchAll();

  $buildUrl = function(array $over = []) use ($q, $filter): string {
      $qs = array_merge(['q' => $q, 'filter' => $filter === 'all' ? '' : $filter], $over);
      $qs = array_filter($qs, fn($v) => $v !== '' && $v !== null);
      return 'index.php' . ($qs ? '?' . http_build_query($qs) : '');
  };
?>
<header class="top lib-top">
  <a href="index.php" class="brand">
    <span class="brand-mark" aria-hidden="true">
      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/></svg>
    </span>
    <strong>Leaf Reader</strong>
  </a>
  <form method="get" action="index.php" class="top-search" id="searchForm">
    <?php if ($filter !== 'all'): ?><input type="hidden" name="filter" value="<?=h($filter)?>"><?php endif; ?>
    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
    <input id="librarySearch" name="q" value="<?=h($q)?>" placeholder="Search books or authors…" aria-label="Search library">
    <?php if ($q !== ''): ?><a href="<?=h($buildUrl(['q' => '', 'p' => '']))?>" class="clear-q" title="Clear search">×</a><?php endif; ?>
  </form>
  <div class="top-actions">
    <?php if ($isAdmin): ?>
      <button class="btn-add" onclick="document.getElementById('upload').showModal()">＋ Add PDF</button>
      <form method="post" action="?action=logout" class="inline-form">
        <input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>">
        <button type="submit">Logout</button>
      </form>
    <?php else: ?>
      <button onclick="document.getElementById('loginModal').showModal()">Admin Login</button>
    <?php endif; ?>
  </div>
</header>
<main class="library">
  <section class="intro-band">
    <div>
      <span class="eyebrow">PERSONAL READING ROOM</span>
      <h1>A little time for a good book.</h1>
      <p class="hero-sub">Quiet, sharp, and distraction-free reading across your collection.</p>
    </div>
    <div class="kpi-row">
      <div class="kpi-box"><strong><?=$totalLibraryBooks?></strong><span><?=$totalLibraryBooks === 1 ? 'Book' : 'Books'?></span></div>
      <div class="kpi-box"><strong><?=$totalPagesRead?></strong><span>Pages read</span></div>
    </div>
  </section>

  <div class="shelf-head">
    <div class="shelf-title">
      <h2>My books</h2>
      <span class="shelf-count">
        <?php if ($filteredCount > $perPage): ?>
          Showing <?=($offset + 1)?>–<?=min($filteredCount, $offset + count($books))?> of <?=$filteredCount?> books
        <?php else: ?>
          <?=$filteredCount?> <?=$filteredCount === 1 ? 'book' : 'books'?>
        <?php endif; ?>
      </span>
    </div>
    <div class="filter-tabs" role="tablist" aria-label="Filter books">
      <a href="<?=h($buildUrl(['filter' => '', 'p' => '']))?>" class="ftab<?=$filter === 'all' ? ' active' : ''?>">All</a>
      <a href="<?=h($buildUrl(['filter' => 'reading', 'p' => '']))?>" class="ftab<?=$filter === 'reading' ? ' active' : ''?>">Reading</a>
      <a href="<?=h($buildUrl(['filter' => 'finished', 'p' => '']))?>" class="ftab<?=$filter === 'finished' ? ' active' : ''?>">Finished</a>
    </div>
  </div>

  <?php if (!$books): ?>
    <div class="empty-shelf">
      <p>No books found matching your filter.</p>
      <?php if ($q !== '' || $filter !== 'all'): ?><a href="index.php" class="primary">Reset filters</a><?php endif; ?>
    </div>
  <?php else: ?>
  <div class="shelf">
    <?php foreach ($books as $b):
      $pages = (int)$b['pages'];
      $curPage = (int)($b['page'] ?? 0);
      $pct = $pages > 0 ? min(100, (int)round($curPage / $pages * 100)) : 0;
      $badgeText = $curPage <= 0 ? 'New' : ($pages > 0 && $curPage >= $pages ? 'Finished' : $pct . '%');
      $thickness = $pages > 0 ? max(7, min(42, (int)round(6 + $pages / 14))) : 14;
      $coverUrl = !empty($b['cover_filename'])
        ? '?book=' . (int)$b['id'] . '&action=cover'
        : ($b['filename'] === 'poro.pdf' ? 'assets/poro-cover.png' : '');
    ?>
    <article class="bookcard" data-search="<?=h($b['title'].' '.$b['author'])?>">
      <a href="?book=<?=$b['id']?>" class="bookstage" style="--thickness: <?=$thickness?>px" title="<?=h($b['title'])?>">
        <span class="stage-badge<?=$pages > 0 && $curPage >= $pages ? ' is-done' : ''?>"><?=h($badgeText)?></span>
        <div class="book3d">
          <div class="book-shadow"></div>
          <div class="book-back"></div>
          <div class="book-top"></div>
          <div class="book-pages"></div>
          <div class="book-front">
            <?php if ($coverUrl !== ''): ?>
              <img src="<?=h($coverUrl)?>" alt="<?=h($b['title'])?> cover">
            <?php else: ?>
              <div class="book-fallback">
                <small>PDF BOOK</small>
                <strong><?=h($b['title'])?></strong>
                <?php if ($b['author'] !== ''): ?><span><?=h($b['author'])?></span><?php endif; ?>
              </div>
            <?php endif; ?>
          </div>
        </div>
      </a>
      <div class="bookmeta">
        <h3><?=h($b['title'])?></h3>
        <p class="book-author"><?=h($b['author'] !== '' ? $b['author'] : 'Unknown author')?></p>
        <div class="prog-row">
          <div class="progtrack" aria-hidden="true"><div class="progfill" style="width:<?=$pct?>%"></div></div>
          <div class="prog-labels"><span><?=$curPage?> / <?=$pages ?: '?'?> pages</span><span><?=$pct?>%</span></div>
        </div>
        <div class="card-actions">
          <a class="primary" href="?book=<?=$b['id']?>"><?=empty($b['page']) ? 'Start reading' : 'Continue reading'?> →</a>
          <?php if ($isAdmin): ?>
            <button type="button" class="edit-btn"
              data-id="<?=(int)$b['id']?>"
              data-title="<?=h($b['title'])?>"
              data-author="<?=h($b['author'])?>"
              data-pages="<?=$pages?>"
              data-cover="<?=h($coverUrl)?>"
              data-has-custom-cover="<?=!empty($b['cover_filename']) ? '1' : '0'?>">Edit</button>
          <?php endif; ?>
        </div>
      </div>
    </article>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <?php if ($filteredCount > $perPage):
    $startPage = max(1, $curPageNum - 2);
    $endPage = min($totalPages, $curPageNum + 2);
  ?>
  <nav class="lib-pagination" aria-label="Library pages">
    <?php if ($curPageNum > 1): ?>
      <a class="pg-link" href="<?=h($buildUrl(['p' => $curPageNum - 1]))?>">← Prev</a>
    <?php else: ?>
      <span class="pg-link disabled">← Prev</span>
    <?php endif; ?>

    <?php if ($startPage > 1): ?>
      <a class="pg-link" href="<?=h($buildUrl(['p' => 1]))?>">1</a>
      <?php if ($startPage > 2): ?><span class="pg-dots">…</span><?php endif; ?>
    <?php endif; ?>

    <?php for ($i = $startPage; $i <= $endPage; $i++): ?>
      <a class="pg-link<?=$i === $curPageNum ? ' active' : ''?>" href="<?=h($buildUrl(['p' => $i]))?>"><?=$i?></a>
    <?php endfor; ?>

    <?php if ($endPage < $totalPages): ?>
      <?php if ($endPage < $totalPages - 1): ?><span class="pg-dots">…</span><?php endif; ?>
      <a class="pg-link" href="<?=h($buildUrl(['p' => $totalPages]))?>"><?=$totalPages?></a>
    <?php endif; ?>

    <?php if ($curPageNum < $totalPages): ?>
      <a class="pg-link" href="<?=h($buildUrl(['p' => $curPageNum + 1]))?>">Next →</a>
    <?php else: ?>
      <span class="pg-link disabled">Next →</span>
    <?php endif; ?>
  </nav>
  <?php endif; ?>
</main>

<?php if ($isAdmin): ?>
<dialog id="upload">
  <form method="post" enctype="multipart/form-data">
    <div class="dialoghead"><h2>Add a book</h2><button type="button" onclick="this.closest('dialog').close()">×</button></div>
    <?php if ($error): ?><p class="form-error"><?=h($error)?></p><?php endif; ?>
    <input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>">
    <label>Title<input name="title" required maxlength="255" value="<?=h($_POST['title'] ?? '')?>"></label>
    <label>Author<input name="author" maxlength="255" value="<?=h($_POST['author'] ?? '')?>"></label>
    <label>PDF file<input type="file" name="pdf" id="pdfInput" accept="application/pdf,.pdf" required><small class="hint" id="pdfMeta">PDF up to 100 MB. Page count is detected automatically.</small></label>
    <label>Page count<input type="number" name="pages" id="pagesInput" min="1" max="50000" placeholder="Auto-detected from PDF" value="<?=h($_POST['pages'] ?? '')?>"><small class="hint">Controls the 3D book thickness (thin for fewer pages, thick for more pages).</small></label>
    <label>Cover image (optional)<input type="file" name="cover" id="coverInput" accept="image/jpeg,image/png,image/webp,.jpg,.jpeg,.png,.webp"><small class="hint">Recommended size: <strong>600 × 900 px</strong> (2:3 portrait), JPG / PNG / WebP, max 5 MB.</small></label>
    <img id="coverPreview" class="cover-preview" alt="Cover preview" hidden>
    <div class="dialogfoot">
      <button type="button" onclick="this.closest('dialog').close()">Cancel</button>
      <button class="primary">Add to library</button>
    </div>
  </form>
</dialog>

<dialog id="editModal">
  <form method="post" action="?action=edit" enctype="multipart/form-data">
    <div class="dialoghead"><h2>Edit book</h2><button type="button" onclick="this.closest('dialog').close()">×</button></div>
    <?php if ($editError): ?><p class="form-error"><?=h($editError)?></p><?php endif; ?>
    <input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>">
    <input type="hidden" name="book_id" id="editBookId" value="<?=h($_POST['book_id'] ?? '')?>">
    <label>Title<input name="title" id="editTitle" required maxlength="255" value="<?=h($_POST['title'] ?? '')?>"></label>
    <label>Author<input name="author" id="editAuthor" maxlength="255" value="<?=h($_POST['author'] ?? '')?>"></label>
    <label>Page count<input type="number" name="pages" id="editPages" min="1" max="50000" value="<?=h($_POST['pages'] ?? '')?>"><small class="hint">Controls the 3D book thickness.</small></label>
    <label>Replace PDF file (optional)<input type="file" name="pdf" id="editPdfInput" accept="application/pdf,.pdf"><small class="hint" id="editPdfMeta">Leave empty to keep existing PDF (max 100 MB).</small></label>
    <label>Replace cover image (optional)<input type="file" name="cover" id="editCoverInput" accept="image/jpeg,image/png,image/webp,.jpg,.jpeg,.png,.webp"><small class="hint">Recommended size: <strong>600 × 900 px</strong> (2:3 portrait), JPG / PNG / WebP, max 5 MB.</small></label>
    <label class="checkbox-row" id="removeCoverRow" hidden><input type="checkbox" name="remove_cover" id="removeCover" value="1"> Remove uploaded cover image</label>
    <img id="editCoverPreview" class="cover-preview" alt="Cover preview" hidden>
    <div class="dialogfoot">
      <button type="submit" form="deleteBookForm" class="danger-btn" onclick="return confirm('Delete this book and its PDF permanently?')">Delete</button>
      <div class="top-actions">
        <button type="button" onclick="this.closest('dialog').close()">Cancel</button>
        <button class="primary">Update book</button>
      </div>
    </div>
  </form>
  <form id="deleteBookForm" method="post" action="?action=delete">
    <input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>">
    <input type="hidden" name="book_id" id="deleteBookId" value="<?=h($_POST['book_id'] ?? '')?>">
  </form>
</dialog>
<?php else: ?>
<dialog id="loginModal">
  <form method="post" action="?action=login">
    <div class="dialoghead"><h2>Admin Login</h2><button type="button" onclick="this.closest('dialog').close()">×</button></div>
    <p class="hint">Reading is public. Log in as admin to upload or edit books.</p>
    <?php if ($loginError): ?><p class="form-error"><?=h($loginError)?></p><?php endif; ?>
    <input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>">
    <label>Admin password<input type="password" name="password" required autocomplete="current-password"></label>
    <div class="dialogfoot">
      <button type="button" onclick="this.closest('dialog').close()">Cancel</button>
      <button class="primary">Login</button>
    </div>
  </form>
</dialog>
<?php endif; ?>

<script>
(() => {
  const inp = document.getElementById('librarySearch');
  const form = document.getElementById('searchForm');
  const totalBooks = <?= (int)$totalLibraryBooks ?>;
  let timer;
  if (!inp) return;
  inp.addEventListener('input', e => {
    const val = e.target.value.trim().toLowerCase();
    if (totalBooks <= 20) {
      document.querySelectorAll('.bookcard').forEach(c => {
        c.hidden = !c.dataset.search.toLowerCase().includes(val);
      });
    } else {
      clearTimeout(timer);
      timer = setTimeout(() => form.submit(), 420);
    }
  });
})();
<?php if ($error && $isAdmin): ?>document.getElementById('upload').showModal();<?php endif; ?>
<?php if ($editError && $isAdmin): ?>document.getElementById('editModal').showModal();<?php endif; ?>
<?php if ($loginError && !$isAdmin): ?>document.getElementById('loginModal').showModal();<?php endif; ?>
</script>
<?php if ($isAdmin): ?>
<script type="module">
function bindCoverPreview(input, img) {
  if (!input || !img) return;
  input.addEventListener('change', () => {
    const f = input.files?.[0];
    if (!f) { return; }
    img.src = URL.createObjectURL(f);
    img.hidden = false;
  });
}

function bindPdfPageDetect(input, pagesEl, metaEl) {
  if (!input || !pagesEl || !metaEl) return;
  input.addEventListener('change', async () => {
    const f = input.files?.[0];
    if (!f) return;
    metaEl.textContent = 'Reading PDF page count…';
    try {
      const lib = await import('https://cdn.jsdelivr.net/npm/pdfjs-dist@4.10.38/build/pdf.mjs');
      lib.GlobalWorkerOptions.workerSrc = 'https://cdn.jsdelivr.net/npm/pdfjs-dist@4.10.38/build/pdf.worker.mjs';
      const buf = await f.arrayBuffer();
      const doc = await lib.getDocument({ data: buf, isEvalSupported: false }).promise;
      pagesEl.value = doc.numPages;
      metaEl.textContent = `Detected ${doc.numPages} pages (${(f.size / 1048576).toFixed(1)} MB).`;
      await doc.destroy();
    } catch {
      metaEl.textContent = 'Could not preview page count in browser; server will detect on upload.';
    }
  });
}

bindCoverPreview(document.getElementById('coverInput'), document.getElementById('coverPreview'));
bindCoverPreview(document.getElementById('editCoverInput'), document.getElementById('editCoverPreview'));
bindPdfPageDetect(document.getElementById('pdfInput'), document.getElementById('pagesInput'), document.getElementById('pdfMeta'));
bindPdfPageDetect(document.getElementById('editPdfInput'), document.getElementById('editPages'), document.getElementById('editPdfMeta'));

const editModal = document.getElementById('editModal');
const editCoverPreview = document.getElementById('editCoverPreview');
const removeCoverRow = document.getElementById('removeCoverRow');
const removeCover = document.getElementById('removeCover');

document.querySelectorAll('.edit-btn').forEach(btn => {
  btn.addEventListener('click', () => {
    document.getElementById('editBookId').value = btn.dataset.id;
    document.getElementById('deleteBookId').value = btn.dataset.id;
    document.getElementById('editTitle').value = btn.dataset.title || '';
    document.getElementById('editAuthor').value = btn.dataset.author || '';
    document.getElementById('editPages').value = btn.dataset.pages || '';
    document.getElementById('editPdfInput').value = '';
    document.getElementById('editCoverInput').value = '';
    document.getElementById('editPdfMeta').textContent = 'Leave empty to keep existing PDF (max 100 MB).';
    removeCover.checked = false;
    removeCoverRow.hidden = btn.dataset.hasCustomCover !== '1';
    if (btn.dataset.cover) {
      editCoverPreview.src = btn.dataset.cover;
      editCoverPreview.hidden = false;
    } else {
      editCoverPreview.hidden = true;
      editCoverPreview.removeAttribute('src');
    }
    editModal.showModal();
  });
});
</script>
<?php endif; ?>
<?php else: ?>
<header class="top readerbar"><a href="index.php" class="backlink"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 18l-6-6 6-6"/></svg><span>My Library</span></a><strong><?=h($book['title'])?></strong><nav><button id="searchBtn" title="Find in book">⌕ Search</button><button id="mark" title="Bookmark">☆</button><button id="settingsBtn">Aa</button><button id="full" title="Fullscreen">⛶</button><button id="focus" title="Focus mode">◉</button></nav></header><main id="reader"><div id="status" role="status">Opening your book…</div><div id="viewport"><div id="book"></div></div><button class="edge prev" id="prev" aria-label="Previous page"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 18l-6-6 6-6"/></svg></button><button class="edge next" id="next" aria-label="Next page"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 18l6-6-6-6"/></svg></button></main><footer class="bottom"><div class="readmeta"><small id="clock">00:00</small><small id="saved" role="status"></small></div><div class="progresswrap"><input id="progress" aria-label="Reading progress" type="range" min="1" max="1" value="1"><div id="pageLabel">Loading…</div></div><div class="pagination"><button id="prev2" aria-label="Previous page"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 18l-6-6 6-6"/></svg></button><form id="jump"><input id="page" inputmode="numeric" type="text" aria-label="Go to page" size="4" value="1"><span id="total"> / …</span><button>Go</button></form><button id="next2" aria-label="Next page"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 18l6-6-6-6"/></svg></button></div></footer><button id="exitFocus" hidden>Exit focus</button>
<dialog id="settings"><div class="dialoghead"><h2>Reading settings</h2><button data-close>×</button></div><label>Theme<select id="theme"><option value="sepia">Sepia — recommended</option><option value="light">Soft Light</option><option value="green">Soft Green</option><option value="dark">Dark Reading</option><option value="auto">Automatic</option><option value="original">Original PDF</option></select></label><label>Layout<select id="layout"><option value="auto">Automatic (2-page desktop, 1-page mobile)</option><option value="single">Single page</option><option value="double">Double page</option><option value="scroll">Scroll reading</option><option value="text">Extracted text mode</option></select></label><label><span>Zoom <small class="val" id="val_zoom"></small></span><input id="zoom" type="range" min="75" max="200" step="5"></label><label><span>Brightness <small class="val" id="val_brightness"></small></span><input id="brightness" type="range" min="65" max="110"></label><label><span>Warmth <small class="val" id="val_warmth"></small></span><input id="warmth" type="range" min="0" max="40"></label><label><span>Text contrast <small class="val" id="val_contrast"></small></span><input id="contrast" type="range" min="80" max="150"></label><label id="fontSizeRow" title="Applies in Extracted text mode; use Zoom for PDF pages"><span>Text size <small class="val" id="val_fontSize"></small></span><input id="fontSize" type="range" min="16" max="30"></label><label><span>Sound volume <small class="val" id="val_volume"></small></span><input id="volume" type="range" min="0" max="100"></label><label><input id="sound" type="checkbox"> Page turning sound</label><label><input id="motion" type="checkbox"> Page curl animation</label><label><input id="texture" type="checkbox"> Paper texture</label><label><input id="reminder" type="checkbox"> 20-20-20 reminder</label><div class="dialogfoot"><button type="button" id="resetSettings">Reset to defaults</button><button data-close class="primary">Done</button></div></dialog>
<dialog id="search"><div class="dialoghead"><h2>Navigate your book</h2><button data-close>×</button></div><form id="find"><input id="query" placeholder="Search words in PDF" required><button>Find</button></form><p id="searchStatus"></p><div id="results"></div><h3>Contents / Bookmarks</h3><div id="contents"></div><div id="bookmarks"></div><h3>Recent reading history</h3><div id="history"></div></dialog>
<script id="boot" type="application/json"><?=json_encode(['id'=>$id,'csrf'=>$_SESSION['csrf'],'page'=>(int)($progress['page']??1),'updated'=>$progress?gmdate('c',strtotime($progress['updated_at'].' UTC')):null,'settings'=>json_decode($progress['settings']??'{}',true),'bookmarks'=>run('SELECT page FROM bookmarks WHERE book_id=? ORDER BY page',[$id])->fetchAll(PDO::FETCH_COLUMN),'history'=>run('SELECT page,visited_at FROM reading_history WHERE book_id=? ORDER BY id DESC LIMIT 15',[$id])->fetchAll(),'seed'=>$book['filename']==='poro.pdf'],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE)?></script><script src="https://cdn.jsdelivr.net/npm/page-flip@2.0.7/dist/js/page-flip.browser.js"></script><script type="module" src="assets/reader.js?v=<?=filemtime(__DIR__.'/assets/reader.js')?>"></script>
<?php endif;?></body></html>
