<?php

// lib/SeriesCard.php
//
// Общие хелперы для страниц серий: карточка серии и бейдж тома.
// Используются series.php и api/series*.php, чтобы плитки совпадали
// с общим дизайном каталога (#booksGrid .book-item).

if (!function_exists('renderSeriesCard')) {
    /**
     * Карточка серии (обложка + название + число книг).
     *
     * @param array  $s        ['id','name','books_count','cover_book_id', ...]
     * @param string $basePath базовый путь приложения ('' или '/lopds')
     * @param string $extra    доп. HTML-бейдж после числа книг (напр. «N у автора»)
     */
    function renderSeriesCard($s, $basePath = '', $extra = '')
    {
        $sid = (int) $s['id'];
        $name = htmlspecialchars($s['name'] ?? '', ENT_QUOTES, 'UTF-8');
        $cnt = (int) ($s['books_count'] ?? 0);
        $url = $basePath . '/series.php?id=' . $sid;

        ob_start();
        ?>
    <div class="col-6 col-md-4 col-lg-3 book-item" data-series-id="<?php echo $sid; ?>">
        <div class="card book-card shadow-sm">
            <div class="book-cover-wrapper">
                <a href="<?php echo htmlspecialchars($url, ENT_QUOTES, 'UTF-8'); ?>" class="text-decoration-none">
                    <img src="<?php echo $basePath; ?>/api/cover.php?series_id=<?php echo $sid; ?>&thumb=1"
                         class="book-cover-img"
                         alt="<?php echo $name; ?>"
                         loading="lazy"
                         onerror="this.style.display='none'; this.parentElement.querySelector('.book-cover-placeholder').style.display='flex'">
                    <div class="book-cover-placeholder" style="display: none;">
                        <div class="text-center text-muted">
                            <i class="fas fa-layer-group fa-3x"></i>
                        </div>
                    </div>
                </a>
                <span class="format-badge badge bg-dark"><i class="fas fa-layer-group"></i></span>
            </div>
            <div class="card-body p-2">
                <h6 class="card-title mb-1 text-truncate">
                    <a href="<?php echo htmlspecialchars($url, ENT_QUOTES, 'UTF-8'); ?>" class="text-decoration-none"><?php echo $name; ?></a>
                </h6>
                <span class="badge bg-secondary"><?php echo sprintf(__('series_books_count'), $cnt); ?></span>
                <?php echo $extra; ?>
            </div>
        </div>
    </div>
        <?php

        return ob_get_clean();
    }
}

if (!function_exists('renderSeriesVolumeBadge')) {
    /**
     * Бейдж «Том N» поверх обложки книги серии (для карточек в серии).
     * Возвращает пустую строку, если номер не определён.
     */
    function renderSeriesVolumeBadge($book)
    {
        $seq = $book['series_seq'] ?? null;
        $label = null;
        if (null !== $seq && '' !== $seq && (float) $seq > 0) {
            $label = (floor((float) $seq) == (float) $seq) ? (string) (int) $seq : (string) (float) $seq;
        } elseif (!empty($book['series_seq_raw'])) {
            $label = (string) $book['series_seq_raw'];
        }
        if (null === $label) {
            return '';
        }

        return '<span class="volume-badge" title="' . htmlspecialchars(__('series_volume'), ENT_QUOTES, 'UTF-8') . '">'
            . '<i class="fas fa-bookmark"></i> '
            . htmlspecialchars(__('series_volume'), ENT_QUOTES, 'UTF-8') . ' '
            . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span>';
    }
}

if (!function_exists('renderMissingVolumeCard')) {
    /**
     * Карточка-заглушка отсутствующего тома серии (ставится на место тома).
     *
     * @param int    $num        номер тома (целый)
     * @param string $seriesName название серии (для поискового запроса)
     * @param string $basePath   базовый путь приложения ('' или '/lopds')
     */
    function renderMissingVolumeCard($num, $seriesName = '', $basePath = '')
    {
        $num = (int) $num;
        $searchUrl = $basePath . '/index.php?q=' . urlencode(trim($seriesName . ' ' . $num));
        $volLabel = htmlspecialchars(__('series_volume'), ENT_QUOTES, 'UTF-8') . ' ' . $num;
        $absent = htmlspecialchars(__('series_volume_absent'), ENT_QUOTES, 'UTF-8');
        $find = htmlspecialchars(__('search_button'), ENT_QUOTES, 'UTF-8');

        ob_start();
        ?>
    <div class="col-6 col-md-4 col-lg-3 book-item missing-volume" data-missing-volume="<?php echo $num; ?>">
        <div class="card book-card shadow-sm missing-card">
            <div class="book-cover-wrapper missing-cover">
                <div class="book-cover-placeholder">
                    <div class="text-center text-muted">
                        <i class="fas fa-file-circle-question fa-3x"></i>
                        <p class="small mb-0"><?php echo $absent; ?></p>
                    </div>
                </div>
                <span class="volume-badge missing-badge"><i class="fas fa-bookmark"></i> <?php echo $volLabel; ?></span>
            </div>
            <div class="card-body p-2">
                <h6 class="card-title mb-1 text-truncate text-muted"><?php echo $volLabel; ?></h6>
                <p class="card-text small text-muted text-truncate mb-1"><?php echo $absent; ?></p>
                <a href="<?php echo htmlspecialchars($searchUrl, ENT_QUOTES, 'UTF-8'); ?>"
                   class="btn btn-sm btn-outline-secondary w-100 mt-1">
                    <i class="fas fa-search me-1"></i><?php echo $find; ?>
                </a>
            </div>
        </div>
    </div>
        <?php

        return ob_get_clean();
    }
}
