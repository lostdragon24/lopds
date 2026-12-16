<?php

// lib/ShelfCard.php
//
// Рендер «умной полки» на главной: заголовок + горизонтальная карусель
// компактных карточек книг. Используется index.php.

if (!function_exists('renderShelfBookCard')) {
    /**
     * Компактная карточка книги для карусели полки.
     */
    function renderShelfBookCard(array $book): string
    {
        $bookId = (int) $book['id'];
        $title = htmlspecialchars($book['title'] ?: __('book_untitled'), ENT_QUOTES, 'UTF-8');
        $author = htmlspecialchars($book['author'] ?: __('book_unknown_author'), ENT_QUOTES, 'UTF-8');
        $fileType = strtoupper(htmlspecialchars($book['file_type'] ?: '?', ENT_QUOTES, 'UTF-8'));

        ob_start();
        ?>
        <a class="shelf-card" href="book_detail.php?id=<?php echo $bookId; ?>"
           title="<?php echo $title; ?>">
            <span class="shelf-card-cover">
                <img src="./api/cover.php?id=<?php echo $bookId; ?>&thumb=1"
                     alt="<?php echo $title; ?>" loading="lazy"
                     onerror="this.style.display='none'; this.parentElement.classList.add('shelf-card-noimg');">
                <span class="format-badge badge bg-dark"><?php echo $fileType; ?></span>
            </span>
            <span class="shelf-card-title"><?php echo $title; ?></span>
            <span class="shelf-card-author"><?php echo $author; ?></span>
        </a>
        <?php

        return ob_get_clean();
    }
}

if (!function_exists('renderShelfCarousel')) {
    /**
     * Полная карусель полки. Пустой список книг — пустая строка.
     *
     * @param array  $shelf    строка полки (id, title, rules, sort_by, ...)
     * @param array  $books    книги полки
     * @param string $basePath базовый путь приложения ('' или '/lopds')
     */
    function renderShelfCarousel(array $shelf, array $books, string $basePath = ''): string
    {
        if (empty($books)) {
            return '';
        }

        $id = (int) ($shelf['id'] ?? 0);
        $title = htmlspecialchars($shelf['title'] ?? '', ENT_QUOTES, 'UTF-8');

        ob_start();
        ?>
        <div class="smart-shelf mb-4">
            <div class="d-flex align-items-center mb-2">
                <i class="fas fa-bookmark text-primary me-2 fa-lg"></i>
                <h5 class="section-title mb-0"><?php echo $title; ?></h5>
                <a href="<?php echo $basePath; ?>/shelf.php?id=<?php echo $id; ?>"
                   class="btn btn-sm btn-outline-secondary ms-auto">
                    <?php echo __('shelf_view_all'); ?> <i class="fas fa-arrow-right ms-1"></i>
                </a>
            </div>
            <div class="shelf-scroller">
                <?php foreach ($books as $book) {
                    echo renderShelfBookCard($book);
                } ?>
            </div>
        </div>
        <?php

        return ob_get_clean();
    }
}
