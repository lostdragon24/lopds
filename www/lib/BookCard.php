<?php

// lib/BookCard.php
//
// Общий рендер карточки книги — используется каталогом (api/books.php)
// и страницами серий (series.php, api/series_books.php), чтобы плитки
// везде выглядели одинаково.

if (!function_exists('renderBookCard')) {
    /**
     * Рендеринг карточки книги.
     *
     * @param array  $book          строка книги (b.* из БД)
     * @param array  $rating        ['votes','average','average_rounded']
     * @param bool   $isFavorite    в избранном ли у пользователя
     * @param string $readableGenre человекочитаемый жанр (или '')
     * @param array  $opts          необязательные настройки:
     *                              - badges: HTML-бейдж(и), размещаемые поверх обложки
     */
    function renderBookCard($book, $rating, $isFavorite, $readableGenre = '', $opts = [])
    {
        // Безопасное экранирование данных
        $bookId = (int) $book['id'];
        $title = htmlspecialchars($book['title'] ?: __('book_untitled'), ENT_QUOTES, 'UTF-8');
        $author = htmlspecialchars($book['author'] ?: '', ENT_QUOTES, 'UTF-8');
        $genre = htmlspecialchars($readableGenre ?: '', ENT_QUOTES, 'UTF-8');
        $authorUrl = urlencode($book['author'] ?? '');
        $fileType = strtoupper(htmlspecialchars($book['file_type'] ?: '?', ENT_QUOTES, 'UTF-8'));
        $addedDate = date('d.m.Y', strtotime($book['added_date']));
        $series = htmlspecialchars(mb_substr($book['series'] ?? '', 0, 20), ENT_QUOTES, 'UTF-8');
        $hasArchive = !empty($book['archive_path']);
        $extraBadges = $opts['badges'] ?? '';

        // Рейтинг
        $ratingHtml = '';
        if ($rating['votes'] > 0) {
            $avgRounded = (float) $rating['average_rounded'];
            for ($i = 1; $i <= 5; ++$i) {
                if ($i <= floor($avgRounded)) {
                    $ratingHtml .= '<i class="fas fa-star text-warning" style="font-size: 0.65em;"></i>';
                } elseif ($i - 0.5 <= $avgRounded) {
                    $ratingHtml .= '<i class="fas fa-star-half-alt text-warning" style="font-size: 0.65em;"></i>';
                } else {
                    $ratingHtml .= '<i class="far fa-star text-warning" style="font-size: 0.65em;"></i>';
                }
            }
            $ratingHtml .= ' <small class="text-muted ms-1">' . number_format((float) $rating['average'], 1) . '</small>';
        } else {
            $ratingHtml = '<small class="text-muted">—</small>';
        }

        // Классы для кнопок избранного
        $favBtnClass = $isFavorite ? 'btn-danger' : 'btn-outline-danger';
        $favIconClass = $isFavorite ? 'fas' : 'far';
        $favTitle = $isFavorite ? __('favorites_remove') : __('favorites_add');
        $listFavClass = $isFavorite ? 'active' : '';

        // Формируем HTML с использованием буферизации
        ob_start();
        ?>
    <div class="col-6 col-md-4 col-lg-3 book-item" data-id="<?php echo $bookId; ?>">
        <div class="card book-card shadow-sm">
            <div class="book-cover-wrapper">
                <a href="book_detail.php?id=<?php echo $bookId; ?>" class="text-decoration-none">
                    <img src="./api/cover.php?id=<?php echo $bookId; ?>&thumb=1"
                         class="book-cover-img"
                         alt="<?php echo $title; ?>"
                         loading="lazy"
                         onerror="this.style.display='none'; this.parentElement.querySelector('.book-cover-placeholder').style.display='flex'">
                    <div class="book-cover-placeholder" style="display: none;">
                        <div class="text-center text-muted">
                            <i class="fas fa-book fa-3x"></i>
                            <p class="small mb-0">No Cover</p>
                        </div>
                    </div>
                </a>

                <div class="cover-actions">
                    <?php if (Config::isDownloadEnabled()) { ?>
                    <a href="./api/download.php?id=<?php echo $bookId; ?>"
                       class="btn btn-sm btn-success cover-btn"
                       title="Скачать">
                        <i class="fas fa-download"></i>
                    </a>
                    <?php } ?>
                    <a href="reader.php?id=<?php echo $bookId; ?>"
                       class="btn btn-sm btn-primary cover-btn"
                       title="Читать онлайн">
                        <i class="fas fa-book-open"></i>
                    </a>
                    <button class="btn btn-sm <?php echo $favBtnClass; ?> cover-btn favorite-btn"
                            data-book-id="<?php echo $bookId; ?>"
                            title="<?php echo $favTitle; ?>">
                        <i class="<?php echo $favIconClass; ?> fa-heart"></i>
                    </button>
                </div>

                <span class="format-badge badge bg-dark"><?php echo $fileType; ?></span>
                <?php if ($hasArchive) { ?>
                <span class="archive-badge badge bg-secondary">
                    <i class="fas fa-archive"></i>
                </span>
                <?php } ?>
                <?php echo $extraBadges; ?>
            </div>

            <div class="card-body p-2">
                <div class="book-info">
                    <h6 class="card-title mb-1 text-truncate">
                        <a href="book_detail.php?id=<?php echo $bookId; ?>" class="text-decoration-none">
                            <?php echo $title; ?>
                        </a>
                    </h6>
                    <p class="card-text small text-muted text-truncate mb-1">
                        <?php if ($author) { ?>
                            <a href="index.php?field=author&q=<?php echo $authorUrl; ?>" class="text-decoration-none">
                                <?php echo $author; ?>
                            </a>
                        <?php } else { ?>
                            <span class="text-muted"><?php echo __('book_unknown_author'); ?></span>
                        <?php } ?>
                    </p>

                    <!-- ЖАНР -->
                    <?php if ($genre) { ?>
                    <p class="card-text small text-muted text-truncate mb-1">
                        <i class="fas fa-tag me-1" style="font-size: 0.65em;"></i>
                        <?php echo $genre; ?>
                    </p>
                    <?php } ?>

                    <div class="book-rating-mini" id="rating-<?php echo $bookId; ?>" data-book-id="<?php echo $bookId; ?>">
                        <?php echo $ratingHtml; ?>
                    </div>
                </div>

                <div class="list-meta d-none">
                    <span class="badge bg-light text-dark border"><?php echo $fileType; ?></span>
                    <span><i class="far fa-calendar-alt me-1"></i><?php echo $addedDate; ?></span>
                    <?php if ($series) { ?>
                    <span class="text-truncate" style="max-width:120px;">
                        <i class="fas fa-bookmark me-1"></i><?php echo $series; ?>
                    </span>
                    <?php } ?>
                    <?php if ($genre) { ?>
                    <span class="text-truncate" style="max-width:100px;">
                        <i class="fas fa-tag me-1"></i><?php echo $genre; ?>
                    </span>
                    <?php } ?>
                </div>

                <div class="list-actions">
                    <?php if (Config::isDownloadEnabled()) { ?>
                    <a href="./api/download.php?id=<?php echo $bookId; ?>"
                       class="btn btn-download"
                       title="Скачать">
                        <i class="fas fa-download"></i>
                    </a>
                    <?php } ?>
                    <a href="reader.php?id=<?php echo $bookId; ?>"
                       class="btn btn-read"
                       title="Читать онлайн">
                        <i class="fas fa-book-open"></i>
                    </a>
                    <button class="btn btn-favorite <?php echo $listFavClass; ?> favorite-btn"
                            data-book-id="<?php echo $bookId; ?>"
                            title="<?php echo $favTitle; ?>">
                        <i class="<?php echo $favIconClass; ?> fa-heart"></i>
                    </button>
                </div>
            </div>
        </div>
    </div>
        <?php

        return ob_get_clean();
    }
}
