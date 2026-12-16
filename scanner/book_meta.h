#ifndef BOOK_META_H
#define BOOK_META_H

typedef struct {
  char *title;
  char *author;
  char *genre;
  char *series;
  int series_number;
  /* Сериализованный список ВСЕХ серий книги (см.
     SeriesManager::parseSeriesAll). Записи разделены RS (0x1E), имя и «сырой»
     номер внутри записи — US (0x1F). Первая запись — «основная» серия
     (совпадает с series/series_number). Управляющие символы RS/US недопустимы в
     XML-тексте, поэтому безопасны. */
  char *series_all;
  int year;
  char *language;
  char *publisher;
  char *description;
  long file_size;
  char *file_hash;
} BookMeta;

#endif
