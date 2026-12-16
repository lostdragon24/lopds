#include "metadata.h"
#include "common.h"
#include "utils.h"
#include <archive.h>
#include <archive_entry.h>
#include <ctype.h>
#include <iconv.h>
#include <locale.h>
#include <poll.h>
#include <signal.h>
#include <stdlib.h>
#include <string.h>
#include <sys/wait.h>
#include <unistd.h>

// Функция для конвертации строки между кодировками
static char* convert_string_encoding(const char* str, const char* from_encoding,
    const char* to_encoding)
{
    if (!str || !from_encoding || !to_encoding) {
        return NULL;
    }

    if (strcasecmp(from_encoding, to_encoding) == 0) {
        return strdup(str);
    }

    iconv_t cd = iconv_open(to_encoding, from_encoding);
    if (cd == (iconv_t)-1) {
        return strdup(str); // Возвращаем оригинал если не можем сконвертировать
    }

    size_t in_len = strlen(str);
    size_t out_len = in_len * 4;
    char* out_buf = malloc(out_len + 1);
    if (!out_buf) {
        iconv_close(cd);
        return strdup(str);
    }

    char* in_ptr = (char*)str;
    char* out_ptr = out_buf;
    size_t in_remaining = in_len;
    size_t out_remaining = out_len;

    memset(out_buf, 0, out_len + 1);

    if (iconv(cd, &in_ptr, &in_remaining, &out_ptr, &out_remaining) == (size_t)-1) {
        free(out_buf);
        iconv_close(cd);
        return strdup(str);
    }

    *out_ptr = '\0';
    iconv_close(cd);

    // Удаляем лишние нулевые символы, если они есть
    size_t actual_len = strlen(out_buf);
    if (actual_len < out_len) {
        char* trimmed = strdup(out_buf);
        free(out_buf);
        return trimmed;
    }

    return out_buf;
}

/*
 * Достать объявленную в XML-декларации кодировку FB2-файла.
 *
 * FB2 — это XML, и почти все файлы начинаются с
 *   <?xml version="1.0" encoding="windows-1251"?>
 * Это самый надёжный источник информации о кодировке: он не зависит от
 * эвристик наподобие «есть ли не-ASCII байты». Ищем только в первых
 * байтах файла (декларация идёт в самом начале).
 *
 * Возвращает указатель на buf с именем кодировки либо NULL, если
 * декларации нет.
 */
static const char* fb2_declared_encoding(const char* content, char* buf,
    size_t bufsz)
{
    if (!content || !buf || bufsz < 2)
        return NULL;

    size_t limit = strlen(content);
    if (limit > 256)
        limit = 256;

    // Ищем "encoding" без учёта регистра в пределах декларации.
    const char* p = content;
    const char* end = content + limit;
    const char* enc = NULL;
    while (p < end) {
        if (strncasecmp(p, "encoding", 8) == 0) {
            enc = p + 8;
            break;
        }
        p++;
    }
    if (!enc)
        return NULL;

    // Пропускаем пробелы и '='
    while (enc < end && (*enc == ' ' || *enc == '\t'))
        enc++;
    if (enc >= end || *enc != '=')
        return NULL;
    enc++;
    while (enc < end && (*enc == ' ' || *enc == '\t'))
        enc++;

    char quote = 0;
    if (enc < end && (*enc == '"' || *enc == '\''))
        quote = *enc++;
    if (!quote)
        return NULL;

    size_t i = 0;
    while (enc < end && *enc && *enc != quote && i + 1 < bufsz) {
        buf[i++] = *enc++;
    }
    buf[i] = '\0';

    return i > 0 ? buf : NULL;
}

/*
 * Привести содержимое FB2 к корректному UTF-8 для разбора.
 *
 * Раньше содержимое целиком конвертировалось из WINDOWS-1251 всякий раз,
 * когда функция detect_encoding() видела хоть один не-ASCII байт. Из-за
 * этого портились:
 *   - файлы в CP866/KOI8-R (жёстко зашитый CP1251);
 *   - корректные UTF-8-файлы с единственным «мусорным» байтом.
 *
 * Теперь порядок такой:
 *   1) строка уже валидный UTF-8 — не трогаем;
 *   2) есть XML-декларация с кодировкой (кроме UTF-8/ASCII) — конвертируем
 *      именно из неё (iconv понимает windows-1251, cp866, koi8-r и т.п.);
 *   3) иначе — различаем однобайтовую кириллицу и UTF-8 с мусором
 *      (normalize_utf8_text): однобайтовое конвертируем, сборный UTF-8
 *      вычищаем, сохраняя корректный текст.
 *
 * Возвращает malloc-строку; вызывающий обязан её освободить.
 */
static char* fb2_content_to_utf8(const char* content)
{
    if (!content)
        return NULL;

    if (is_valid_utf8_string(content))
        return safe_strdup(content);

    char enc[64];
    const char* declared = fb2_declared_encoding(content, enc, sizeof(enc));
    if (declared && strcasecmp(declared, "UTF-8") != 0 && strcasecmp(declared, "UTF8") != 0 && strcasecmp(declared, "US-ASCII") != 0 && strcasecmp(declared, "ASCII") != 0) {
        char* converted = convert_string_encoding(content, declared, "UTF-8");
        if (converted && is_valid_utf8_string(converted))
            return converted;
        if (converted)
            free(converted);
    }

    // Декларации нет (или она не помогла): эвристика по содержимому.
    return normalize_utf8_text(content);
}

// ============================================================
// СЕРИИ: сбор нескольких серий книги и их сериализация
// ============================================================
// books.series_all хранит список серий в компактном формате:
//   записи разделены RS (0x1E), внутри записи имя и «сырой» номер — US (0x1F).
// Эти управляющие символы недопустимы в тексте XML 1.0, поэтому конфликт
// с реальными названиями невозможен; парсит их PHP (SeriesManager).
#define SERIES_RS '\x1E'
#define SERIES_US '\x1F'

typedef struct {
    char* name;
    char* number_raw; // «сырой» номер ("3", "1.5", ...) либо NULL
} SeriesEntry;

/* Есть ли у серии положительный номер. Понимает дробные ("1.5"). */
static int series_number_positive(const char* raw)
{
    if (!raw || !raw[0])
        return 0;
    char* end = NULL;
    double v = strtod(raw, &end);
    return (end != raw && v > 0.0) ? 1 : 0;
}

static void series_entries_free(SeriesEntry* entries, int count)
{
    if (!entries)
        return;
    for (int i = 0; i < count; i++) {
        free(entries[i].name);
        free(entries[i].number_raw);
    }
    free(entries);
}

static int series_entries_contains(const SeriesEntry* entries, int count,
    const char* name, const char* number_raw)
{
    const char* b = number_raw ? number_raw : "";
    for (int i = 0; i < count; i++) {
        if (strcmp(entries[i].name, name) != 0)
            continue;
        const char* a = entries[i].number_raw ? entries[i].number_raw : "";
        if (strcmp(a, b) == 0)
            return 1;
    }
    return 0;
}

/* Добавить запись. Всегда забирает владение name/number_raw (при дубликате
   освобождает их). Возвращает (возможно, перевыделенный) массив. */
static SeriesEntry* series_entries_add(SeriesEntry* entries, int* count,
    int* cap, char* name, char* number_raw)
{
    if (series_entries_contains(entries, *count, name, number_raw)) {
        free(name);
        free(number_raw);
        return entries;
    }
    if (*count == *cap) {
        int ncap = *cap ? *cap * 2 : 4;
        SeriesEntry* ne = realloc(entries, (size_t)ncap * sizeof(*ne));
        if (!ne) {
            free(name);
            free(number_raw);
            return entries;
        }
        entries = ne;
        *cap = ncap;
    }
    entries[*count].name = name;
    entries[*count].number_raw = number_raw;
    (*count)++;
    return entries;
}

/* Сериализовать список в series_all, поставив «основную» серию (первую с
   номером, иначе первую) в начало. Массив entries переупорядочивается на
   месте; владение строками не меняется. */
static char* series_entries_build_all(SeriesEntry* entries, int count)
{
    if (!entries || count <= 0)
        return NULL;

    int main = -1;
    for (int i = 0; i < count; i++) {
        if (series_number_positive(entries[i].number_raw)) {
            main = i;
            break;
        }
    }
    if (main > 0) {
        SeriesEntry t = entries[0];
        entries[0] = entries[main];
        entries[main] = t;
    }

    size_t cap = 1;
    for (int i = 0; i < count; i++) {
        cap += strlen(entries[i].name) + 2;
        if (entries[i].number_raw)
            cap += strlen(entries[i].number_raw);
    }

    char* buf = malloc(cap);
    if (!buf)
        return NULL;

    char* d = buf;
    for (int i = 0; i < count; i++) {
        if (i)
            *d++ = SERIES_RS;
        size_t nl = strlen(entries[i].name);
        memcpy(d, entries[i].name, nl);
        d += nl;
        *d++ = SERIES_US;
        if (entries[i].number_raw) {
            size_t rl = strlen(entries[i].number_raw);
            memcpy(d, entries[i].number_raw, rl);
            d += rl;
        }
    }
    *d = '\0';

    return buf;
}

/* Публичная обёртка: series_all из одной серии (INPX, PDF и т.п.). */
char* book_meta_series_all_single(const char* name, const char* number_raw)
{
    if (!name || !name[0])
        return NULL;
    SeriesEntry e = { (char*)name, (char*)number_raw };
    return series_entries_build_all(&e, 1);
}

/* Есть ли needle внутри буфера длиной n. */
static int str_contains_n(const char* hay, size_t n, const char* needle)
{
    size_t m = strlen(needle);
    if (m == 0 || n < m)
        return 0;
    for (size_t i = 0; i + m <= n; i++) {
        if (memcmp(hay + i, needle, m) == 0)
            return 1;
    }
    return 0;
}

/* Значение атрибута attr_name внутри тега [tag, tag+tag_len). Учитывает
   одинарные и двойные кавычки; NULL, если атрибута нет. */
static char* xml_find_attr(const char* tag, size_t tag_len,
    const char* attr_name)
{
    size_t an = strlen(attr_name);
    if (an == 0 || tag_len < an)
        return NULL;

    for (size_t i = 0; i + an <= tag_len; i++) {
        if (strncmp(tag + i, attr_name, an) != 0)
            continue;
        // Граница атрибута: перед именем — пробел, '<' или '/'.
        if (i > 0) {
            char prev = tag[i - 1];
            if (!isspace((unsigned char)prev) && prev != '<' && prev != '/')
                continue;
        }
        size_t j = i + an;
        while (j < tag_len && isspace((unsigned char)tag[j]))
            j++;
        if (j >= tag_len || tag[j] != '=')
            continue;
        j++;
        while (j < tag_len && isspace((unsigned char)tag[j]))
            j++;
        if (j >= tag_len)
            return NULL;
        char q = tag[j];
        if (q != '"' && q != '\'')
            return NULL;
        j++;
        size_t vs = j;
        while (j < tag_len && tag[j] != q)
            j++;
        size_t vlen = j - vs;
        char* val = malloc(vlen + 1);
        if (!val)
            return NULL;
        memcpy(val, tag + vs, vlen);
        val[vlen] = '\0';
        return val;
    }
    return NULL;
}

/* Все <sequence> из FB2 в порядке появления (в пределах <title-info>, если
   он есть). Учитывает вложенные теги и <sequence>Текст</sequence>.
   Возвращает массив, *out_count — число элементов (может быть 0/NULL). */
static SeriesEntry* extract_fb2_sequences(const char* xml, int* out_count)
{
    if (out_count)
        *out_count = 0;
    if (!xml)
        return NULL;

    const char* region = xml;
    const char* region_end = xml + strlen(xml);
    const char* ti = strstr(xml, "<title-info");
    if (ti) {
        const char* tie = strstr(ti, "</title-info>");
        if (tie) {
            region = ti;
            region_end = tie;
        }
    }

    SeriesEntry* entries = NULL;
    int count = 0, cap = 0;
    const char* p = region;

    while (p < region_end) {
        const char* lt = strstr(p, "<sequence");
        if (!lt || lt >= region_end)
            break;

        char after = lt[9]; // символ сразу после "<sequence"
        if (after != '>' && after != '/' && !isspace((unsigned char)after)) {
            p = lt + 9;
            continue;
        }

        const char* gt = strchr(lt, '>');
        if (!gt || gt >= region_end)
            break;
        size_t tag_len = (size_t)(gt - lt) + 1;

        char* name = xml_find_attr(lt, tag_len, "name");
        char* number = xml_find_attr(lt, tag_len, "number");

        // <sequence>Название</sequence> без атрибута name.
        if (!name && *gt == '>') {
            const char* close = strstr(gt, "</sequence>");
            if (close && close < region_end) {
                size_t clen = (size_t)(close - (gt + 1));
                if (clen > 0 && clen < 1000) {
                    char* raw = malloc(clen + 1);
                    if (raw) {
                        memcpy(raw, gt + 1, clen);
                        raw[clen] = '\0';
                        trim_string(raw);
                        if (raw[0])
                            name = raw;
                        else
                            free(raw);
                    }
                }
            }
        }

        if (name) {
            char* cleaned = clean_html_tags(name);
            if (cleaned) {
                free(name);
                name = cleaned;
            }
            trim_string(name);
            if (name[0]) {
                if (number) {
                    trim_string(number);
                    if (!number[0]) {
                        free(number);
                        number = NULL;
                    }
                }
                entries = series_entries_add(entries, &count, &cap, name, number);
                name = NULL;
                number = NULL;
            }
        }
        free(name);
        free(number);

        p = gt + 1;
    }

    if (out_count)
        *out_count = count;
    return entries;
}

/* Серия EPUB 3 из belongs-to-collection. Предпочитает коллекцию, у которой
   refinement collection-type="series"; если таких нет — первую (lenient). */
static char* extract_epub_collection_series(const char* xml)
{
    if (!xml)
        return NULL;

    const char* p = xml;
    char* fallback = NULL;

    while ((p = strstr(p, "<meta")) != NULL) {
        const char* gt = strchr(p, '>');
        if (!gt)
            break;
        size_t tag_len = (size_t)(gt - p) + 1;

        char* prop = xml_find_attr(p, tag_len, "property");
        int is_btc = prop && strcmp(prop, "belongs-to-collection") == 0;
        free(prop);

        if (is_btc) {
            char* value = NULL;
            const char* vs = gt + 1;
            const char* ve = strstr(vs, "</meta>");
            if (ve) {
                size_t vlen = (size_t)(ve - vs);
                char* tmp = malloc(vlen + 1);
                if (tmp) {
                    memcpy(tmp, vs, vlen);
                    tmp[vlen] = '\0';
                    trim_string(tmp);
                    char* dec = decode_html_entities(tmp);
                    if (dec) {
                        free(tmp);
                        tmp = dec;
                    }
                    trim_string(tmp);
                    if (tmp[0])
                        value = tmp;
                    else
                        free(tmp);
                }
            }

            if (value) {
                int is_series = 0;
                char* id = xml_find_attr(p, tag_len, "id");
                if (id && id[0]) {
                    char needle[320];
                    snprintf(needle, sizeof(needle), "refines=\"#%s\"", id);
                    const char* r = strstr(xml, needle);
                    if (r) {
                        const char* rg = strchr(r, '>');
                        if (rg) {
                            const char* re = strstr(rg, "</meta>");
                            if (re) {
                                size_t rlen = (size_t)(re - r);
                                if (rlen > 1024)
                                    rlen = 1024;
                                if (str_contains_n(r, rlen, "collection-type") && str_contains_n(r, rlen, "series"))
                                    is_series = 1;
                            }
                        }
                    }
                }
                free(id);

                if (is_series) {
                    free(fallback);
                    return value;
                }
                if (!fallback)
                    fallback = value;
                else
                    free(value);
            }
        }

        p = gt + 1;
    }

    return fallback;
}

// Вспомогательная функция для парсинга EPUB метаданных
static BookMeta* parse_epub_metadata(const char* content_opf)
{
    if (!content_opf)
        return NULL;

    BookMeta* meta = calloc(1, sizeof(BookMeta));
    if (!meta)
        return NULL;

    // Извлекаем метаданные
    meta->title = extract_xml_tag(content_opf, "title");
    if (!meta->title) {
        meta->title = extract_xml_tag(content_opf, "dc:title");
    }

    meta->author = extract_xml_tag(content_opf, "creator");
    if (!meta->author) {
        meta->author = extract_xml_tag(content_opf, "dc:creator");
    }

    meta->genre = extract_xml_tag(content_opf, "subject");
    if (!meta->genre) {
        meta->genre = extract_xml_tag(content_opf, "dc:subject");
    }

    meta->description = extract_xml_tag(content_opf, "description");
    if (!meta->description) {
        meta->description = extract_xml_tag(content_opf, "dc:description");
    }

    meta->language = extract_xml_tag(content_opf, "language");
    if (!meta->language) {
        meta->language = extract_xml_tag(content_opf, "dc:language");
    }

    meta->publisher = extract_xml_tag(content_opf, "publisher");
    if (!meta->publisher) {
        meta->publisher = extract_xml_tag(content_opf, "dc:publisher");
    }

    // Дата
    char* date = extract_xml_tag(content_opf, "date");
    if (!date) {
        date = extract_xml_tag(content_opf, "dc:date");
    }
    if (date) {
        // Ищем 4 цифры подряд (год)
        char* p = date;
        while (*p) {
            if (isdigit(p[0]) && isdigit(p[1]) && isdigit(p[2]) && isdigit(p[3])) {
                meta->year = atoi(p);
                break;
            }
            p++;
        }
        free(date);
    }

    // Серия (Calibre EPUB 2: name=, EPUB 3: property=belongs-to-collection)
    char* series = extract_xml_meta_by_name(content_opf, "calibre:series");
    char* series_index = NULL;
    if (series) {
        series_index = extract_xml_meta_by_name(content_opf, "calibre:series_index");
    } else {
        series = extract_epub_collection_series(content_opf);
        if (series) {
            // EPUB 3: group-position
            series_index = extract_xml_meta_by_name(content_opf, "group-position");
        }
    }

    if (series && series[0]) {
        char* cleaned = clean_html_tags(series);
        if (cleaned) {
            free(series);
            series = cleaned;
        }
        trim_string(series);
        if (series[0]) {
            if (series_index) {
                trim_string(series_index);
                if (!series_index[0]) {
                    free(series_index);
                    series_index = NULL;
                }
            }
            meta->series_all = book_meta_series_all_single(series, series_index);
            meta->series = strdup(series);
            if (series_index) {
                meta->series_number = atoi(series_index);
            }
        }
    }
    free(series_index);
    free(series);

    // Значения по умолчанию
    if (!meta->title)
        meta->title = strdup("Unknown Title");
    if (!meta->author)
        meta->author = strdup("Unknown Author");

    return meta;
}

BookMeta* parse_metadata(const char* filepath, const char* file_type,
    Config* config)
{
    BookMeta* meta = calloc(1, sizeof(BookMeta));
    if (!meta) {
        return NULL;
    }

    // Защита от NULL file_type (все дальнейшие strcasecmp требуют строку)
    if (!file_type) {
        file_type = "unknown";
    }

    // Инициализируем все поля
    meta->title = NULL;
    meta->author = NULL;
    meta->genre = NULL;
    meta->series = NULL;
    meta->language = NULL;
    meta->publisher = NULL;
    meta->description = NULL;
    meta->file_size = 0;
    meta->series_number = 0;
    meta->year = 0;

    if (strcasecmp(file_type, "fb2") == 0) {
        BookMeta* fb2_meta = parse_fb2(filepath);
        if (fb2_meta) {
            // Копируем данные из fb2_meta в meta
            if (fb2_meta->title) {
                // Проверяем кодировку и конвертируем в UTF-8 если нужно
                int encoding = detect_encoding(fb2_meta->title);
                if (encoding == 2) { // WINDOWS-1251
                    meta->title = convert_string_encoding(fb2_meta->title, "WINDOWS-1251", "UTF-8");
                } else {
                    meta->title = strdup(fb2_meta->title);
                }
            }

            if (fb2_meta->author) {
                int encoding = detect_encoding(fb2_meta->author);
                if (encoding == 2) {
                    meta->author = convert_string_encoding(fb2_meta->author,
                        "WINDOWS-1251", "UTF-8");
                } else {
                    meta->author = strdup(fb2_meta->author);
                }
            }

            if (fb2_meta->genre) {
                int encoding = detect_encoding(fb2_meta->genre);
                if (encoding == 2) {
                    meta->genre = convert_string_encoding(fb2_meta->genre, "WINDOWS-1251", "UTF-8");
                } else {
                    meta->genre = strdup(fb2_meta->genre);
                }
            }

            if (fb2_meta->series) {
                int encoding = detect_encoding(fb2_meta->series);
                if (encoding == 2) {
                    meta->series = convert_string_encoding(fb2_meta->series,
                        "WINDOWS-1251", "UTF-8");
                } else {
                    meta->series = strdup(fb2_meta->series);
                }
            }

            if (fb2_meta->language) {
                meta->language = strdup(fb2_meta->language);
            }

            if (fb2_meta->publisher) {
                int encoding = detect_encoding(fb2_meta->publisher);
                if (encoding == 2) {
                    meta->publisher = convert_string_encoding(fb2_meta->publisher,
                        "WINDOWS-1251", "UTF-8");
                } else {
                    meta->publisher = strdup(fb2_meta->publisher);
                }
            }

            if (fb2_meta->description) {
                int encoding = detect_encoding(fb2_meta->description);
                if (encoding == 2) {
                    meta->description = convert_string_encoding(fb2_meta->description,
                        "WINDOWS-1251", "UTF-8");
                } else {
                    meta->description = strdup(fb2_meta->description);
                }
            }

            meta->series_number = fb2_meta->series_number;
            if (fb2_meta->series_all)
                meta->series_all = strdup(fb2_meta->series_all);
            meta->year = fb2_meta->year;

            free_book_meta(fb2_meta);
        }
    } else if (strcasecmp(file_type, "epub") == 0) {
        BookMeta* epub_meta = parse_epub(filepath, config);
        if (epub_meta) {
            // EPUB обычно уже в UTF-8, но на всякий случай проверяем
            if (epub_meta->title) {
                meta->title = strdup(epub_meta->title);
            }
            if (epub_meta->author) {
                meta->author = strdup(epub_meta->author);
            }
            if (epub_meta->genre) {
                meta->genre = strdup(epub_meta->genre);
            }
            if (epub_meta->series) {
                meta->series = strdup(epub_meta->series);
            }
            if (epub_meta->language) {
                meta->language = strdup(epub_meta->language);
            }
            if (epub_meta->publisher) {
                meta->publisher = strdup(epub_meta->publisher);
            }
            if (epub_meta->description) {
                meta->description = strdup(epub_meta->description);
            }
            meta->series_number = epub_meta->series_number;
            if (epub_meta->series_all)
                meta->series_all = strdup(epub_meta->series_all);
            meta->year = epub_meta->year;

            free_book_meta(epub_meta);
        }
    } else if (strcasecmp(file_type, "pdf") == 0) {
        BookMeta* pdf_meta = parse_pdf(filepath, config);
        if (pdf_meta) {
            if (pdf_meta->title)
                meta->title = strdup(pdf_meta->title);
            if (pdf_meta->author)
                meta->author = strdup(pdf_meta->author);
            if (pdf_meta->series)
                meta->series = strdup(pdf_meta->series);
            if (pdf_meta->language)
                meta->language = strdup(pdf_meta->language);
            if (pdf_meta->publisher)
                meta->publisher = strdup(pdf_meta->publisher);
            meta->series_number = pdf_meta->series_number;
            if (pdf_meta->series_all)
                meta->series_all = strdup(pdf_meta->series_all);
            meta->year = pdf_meta->year;
            free_book_meta(pdf_meta);
        }
    }

    // если не удалось распарсить или неподдерживаемый формат
    if (!meta->title) {
        const char* filename = strrchr(filepath, '/');
        filename = filename ? filename + 1 : filepath;

        const char* dash = strstr(filename, " - ");
        if (dash) {
            meta->author = strndup(filename, dash - filename);
            const char* title_start = dash + 3;
            const char* dot = strrchr(title_start, '.');
            if (dot) {
                meta->title = strndup(title_start, dot - title_start);
            } else {
                meta->title = strdup(title_start);
            }
        } else {
            const char* dot = strrchr(filename, '.');
            if (dot) {
                meta->title = strndup(filename, dot - filename);
            } else {
                meta->title = strdup(filename);
            }
        }
    }

    // Гарантируем, что title и author не NULL
    if (!meta->title)
        meta->title = strdup("Unknown Title");
    if (!meta->author)
        meta->author = strdup("Unknown Author");

    // Если источник не дал series_all (PDF, эвристики), но серия есть —
    // синтезируем одну запись, чтобы PHP-rebuild работал единообразно.
    if (!meta->series_all && meta->series && meta->series[0]) {
        char numbuf[32];
        const char* raw = NULL;
        if (meta->series_number > 0) {
            snprintf(numbuf, sizeof(numbuf), "%d", meta->series_number);
            raw = numbuf;
        }
        meta->series_all = book_meta_series_all_single(meta->series, raw);
    }

    return meta;
}

BookMeta* parse_fb2(const char* filepath)
{
    BookMeta* meta = calloc(1, sizeof(BookMeta));
    if (!meta)
        return NULL;

    char* content = read_file_content(filepath);
    if (!content) {
        free_book_meta(meta);
        return NULL;
    }

    char* content_to_parse = fb2_content_to_utf8(content);
    if (!content_to_parse) {
        free(content);
        free_book_meta(meta);
        return NULL;
    }

    meta->title = extract_xml_tag_content(content_to_parse, "book-title");
    meta->author = extract_fb2_author(content_to_parse);
    meta->genre = extract_xml_tag_content(content_to_parse, "genre");

    int seq_count = 0;
    SeriesEntry* seqs = extract_fb2_sequences(content_to_parse, &seq_count);
    if (seqs && seq_count > 0) {
        meta->series_all = series_entries_build_all(seqs, seq_count);
        meta->series = strdup(seqs[0].name);
        if (seqs[0].number_raw)
            meta->series_number = atoi(seqs[0].number_raw);
    }
    series_entries_free(seqs, seq_count);

    char* date = extract_xml_tag_content(content_to_parse, "date");
    if (date) {
        char* year_ptr = date;
        while (*year_ptr) {
            if (isdigit((unsigned char)*year_ptr) && isdigit((unsigned char)*(year_ptr + 1)) && isdigit((unsigned char)*(year_ptr + 2)) && isdigit((unsigned char)*(year_ptr + 3))) {
                meta->year = atoi(year_ptr);
                break;
            }
            year_ptr++;
        }
        free(date);
    }

    meta->language = extract_xml_tag_content(content_to_parse, "lang");
    meta->publisher = extract_xml_tag_content(content_to_parse, "publisher");

    char* annotation = extract_xml_tag_content(content_to_parse, "annotation");
    if (annotation) {
        meta->description = annotation;
    } else {
    }

    // Вариант для title если не найден
    if (!meta->title) {
        const char* filename = strrchr(filepath, '/');
        filename = filename ? filename + 1 : filepath;
        const char* dot = strrchr(filename, '.');
        if (dot) {
            meta->title = strndup(filename, dot - filename);
        } else {
            meta->title = strdup(filename);
        }
    }

    // Вариант для author если не найден
    if (!meta->author) {
        meta->author = strdup("Unknown Author");
    }

    free(content);
    free(content_to_parse);

    return meta;
}

BookMeta* parse_fb2_from_memory(const char* content, size_t content_size)
{
    BookMeta* meta = calloc(1, sizeof(BookMeta));
    if (!meta)
        return NULL;

    char* content_copy = malloc(content_size + 1);
    if (!content_copy) {
        free_book_meta(meta);
        return NULL;
    }
    memcpy(content_copy, content, content_size);
    content_copy[content_size] = '\0';

    char* content_to_parse = fb2_content_to_utf8(content_copy);
    free(content_copy);
    if (!content_to_parse) {
        free_book_meta(meta);
        return NULL;
    }

    meta->title = extract_xml_tag_content(content_to_parse, "book-title");
    meta->author = extract_fb2_author(content_to_parse);
    meta->genre = extract_xml_tag_content(content_to_parse, "genre");

    int seq_count = 0;
    SeriesEntry* seqs = extract_fb2_sequences(content_to_parse, &seq_count);
    if (seqs && seq_count > 0) {
        meta->series_all = series_entries_build_all(seqs, seq_count);
        meta->series = strdup(seqs[0].name);
        if (seqs[0].number_raw)
            meta->series_number = atoi(seqs[0].number_raw);
    }
    series_entries_free(seqs, seq_count);

    char* date = extract_xml_tag_content(content_to_parse, "date");
    if (date) {
        char* year_ptr = date;
        while (*year_ptr) {
            if (isdigit((unsigned char)*year_ptr) && isdigit((unsigned char)*(year_ptr + 1)) && isdigit((unsigned char)*(year_ptr + 2)) && isdigit((unsigned char)*(year_ptr + 3))) {
                meta->year = atoi(year_ptr);
                break;
            }
            year_ptr++;
        }
        free(date);
    }

    meta->language = extract_xml_tag_content(content_to_parse, "lang");
    meta->publisher = extract_xml_tag_content(content_to_parse, "publisher");

    char* annotation = extract_xml_tag_content(content_to_parse, "annotation");
    if (annotation) {
        if (strlen(annotation) > 10000) {
            char* short_desc = strndup(annotation, 10000);
            if (short_desc) {
                meta->description = short_desc;
                free(annotation);
            } else {
                meta->description = annotation;
            }
        } else {
            meta->description = annotation;
        }
    }

    free(content_to_parse);

    return meta;
}

/* СОВМЕСТИМОСТЬ: имя первой <sequence> в порядке появления. */
char* extract_fb2_sequence(const char* xml)
{
    int count = 0;
    SeriesEntry* entries = extract_fb2_sequences(xml, &count);
    char* result = NULL;
    if (entries && count > 0)
        result = strdup(entries[0].name);
    series_entries_free(entries, count);
    return result;
}

/* СОВМЕСТИМОСТЬ: номер первой <sequence> (целая часть). */
int extract_fb2_sequence_number(const char* xml)
{
    int count = 0;
    SeriesEntry* entries = extract_fb2_sequences(xml, &count);
    int result = 0;
    if (entries && count > 0 && entries[0].number_raw)
        result = atoi(entries[0].number_raw);
    series_entries_free(entries, count);
    return result;
}

char* extract_xml_tag_content(const char* xml, const char* tag_name)
{
    char open_tag[256], close_tag[256];
    snprintf(open_tag, sizeof(open_tag), "<%s>", tag_name);
    snprintf(close_tag, sizeof(close_tag), "</%s>", tag_name);

    const char* start = strstr(xml, open_tag);
    if (!start)
        return NULL;

    start += strlen(open_tag);
    const char* end = strstr(start, close_tag);
    if (!end)
        return NULL;

    size_t len = end - start;
    char* content = malloc(len + 1);
    if (!content)
        return NULL;

    strncpy(content, start, len);
    content[len] = '\0';

    trim_string(content);

    if (strcmp(tag_name, "annotation") == 0) {

        const char* desc_start = strstr(xml, "<description>");
        if (desc_start) {
            const char* title_info = strstr(desc_start, "<title-info>");
            if (title_info) {
                const char* ann = strstr(title_info, "<annotation>");
                if (ann) {
                    ann += strlen("<annotation>");
                    const char* ann_end = strstr(ann, "</annotation>");
                    if (ann_end) {
                        size_t inner_len = ann_end - ann;
                        char* new_content = malloc(inner_len + 1);
                        if (new_content) {
                            free(content);
                            content = new_content;
                            memcpy(content, ann, inner_len);
                            content[inner_len] = '\0';
                            trim_string(content);

                            char* cleaned = clean_html_tags(content);
                            if (cleaned) {
                                free(content);
                                content = cleaned;
                            }

                            return content;
                        }
                    }
                }
            }
        }
    }

    char* cleaned = clean_html_tags(content);
    if (cleaned) {
        free(content);
        content = cleaned;
    }

    trim_string(content);
    return content;
}

/* Контент тега <tag> или <tag attr=...> в диапазоне [start; fence).
   В отличие от extract_xml_tag_content не пропускает теги с атрибутами
   (например <first-name xml:lang="ru">). Пустой тег - NULL. */
static char* extract_xml_tag_range(const char* start, const char* fence,
    const char* tag)
{
    if (!start || !fence || start >= fence)
        return NULL;
    size_t tlen = strlen(tag);
    for (const char* p = start; p + tlen + 1 < fence; p++) {
        if (p[0] != '<' || strncmp(p + 1, tag, tlen) != 0)
            continue;
        char next = p[1 + tlen];
        if (next != '>' && next != ' ' && next != '/' && next != '\t' && next != '\n' && next != '\r')
            continue;
        const char* content;
        if (next == '>') {
            content = p + tlen + 2;
        } else {
            const char* gt = memchr(p + tlen + 1, '>', (size_t)(fence - (p + tlen + 1)) + 1);
            if (!gt)
                return NULL;
            content = gt + 1;
            if (content[-1] != '>' || *(gt - 1) == '/')
                return NULL; /* самозакрытый <tag ... /> - содержимого нет */
        }
        char close_tag[96];
        if ((size_t)snprintf(close_tag, sizeof(close_tag), "</%s>", tag) >= sizeof(close_tag))
            return NULL;
        const char* ce = strstr(content, close_tag);
        if (!ce || ce > fence)
            return NULL;
        size_t len = (size_t)(ce - content);
        if (len == 0)
            return NULL;
        char* out = malloc(len + 1);
        if (!out)
            return NULL;
        memcpy(out, content, len);
        out[len] = '\0';

        /* Декодируем сущности (например, &#1042;&#1083;... в имени автора). */
        char* decoded = decode_html_entities(out);
        if (decoded) {
            free(out);
            out = decoded;
        }
        return out;
    }
    return NULL;
}

char* extract_fb2_author(const char* xml)
{
    if (!xml)
        return NULL;

    /* Первый блок <author> (в fb2 это <title-info><author> - именно там
       писатель; автор из <document-info> (создатель файла) не берём). */
    const char* author_start = xml;
    for (;;) {
        const char* hit = strstr(author_start, "<author");
        if (!hit)
            return NULL;
        char next = hit[7]; /* длина "<author" = 7 */
        if (next == '>' || next == ' ' || next == '/' || next == '\t' || next == '\n' || next == '\r') {
            author_start = hit;
            break;
        }
        author_start = hit + 1; /* <authors> и прочие «ложные префиксы» */
    }
    const char* author_end = strstr(author_start, "</author>");
    if (!author_end)
        return NULL;

    char* first_name = extract_xml_tag_range(author_start, author_end, "first-name");
    char* middle_name = extract_xml_tag_range(author_start, author_end, "middle-name");
    char* last_name = extract_xml_tag_range(author_start, author_end, "last-name");

    char* author = NULL;
    /* Сохраним прежний формат «Имя Фамилия». Отчество (middle-name)
       используется только когда last-name отсутствует, чтобы не менять
       вид уже распарсенных авторов. */
    if (first_name && last_name) {
        author = malloc(strlen(first_name) + strlen(last_name) + 2);
        if (author) {
            sprintf(author, "%s %s", first_name, last_name);
        }
    } else if (first_name && middle_name) {
        author = malloc(strlen(first_name) + strlen(middle_name) + 2);
        if (author) {
            sprintf(author, "%s %s", first_name, middle_name);
        }
    } else if (first_name) {
        author = strdup(first_name);
    } else if (last_name) {
        author = strdup(last_name);
    } else if (middle_name) {
        author = strdup(middle_name);
    }
    free(first_name);
    free(middle_name);
    free(last_name);

    /* nickname / nick-name - типично для собраний сочинений:
       «<author><nickname>Л. Н. Толстой</nickname></author>» */
    if (!author) {
        char* nick = extract_xml_tag_range(author_start, author_end, "nickname");
        if (!nick)
            nick = extract_xml_tag_range(author_start, author_end, "nick-name");
        if (nick) {
            for (char* q = nick; *q; q++)
                if (*q == '_')
                    *q = ' ';
            trim_string(nick);
            if (*nick)
                author = nick;
            else
                free(nick);
        }
    }

    if (author)
        trim_string(author);

    return author;
}

void free_book_meta(BookMeta* meta)
{
    if (!meta)
        return;

    if (meta->title) {
        free(meta->title);
        meta->title = NULL;
    }
    if (meta->author) {
        free(meta->author);
        meta->author = NULL;
    }
    if (meta->genre) {
        free(meta->genre);
        meta->genre = NULL;
    }
    if (meta->series) {
        free(meta->series);
        meta->series = NULL;
    }
    if (meta->series_all) {
        free(meta->series_all);
        meta->series_all = NULL;
    }
    if (meta->language) {
        free(meta->language);
        meta->language = NULL;
    }
    if (meta->publisher) {
        free(meta->publisher);
        meta->publisher = NULL;
    }
    if (meta->description) {
        free(meta->description);
        meta->description = NULL;
    }
    if (meta->file_hash) {
        free(meta->file_hash);
        meta->file_hash = NULL;
    }
    free(meta);
}

BookMeta* parse_epub(const char* filepath, Config* config)
{
    if (!filepath) {
        log_message(config, "ERROR", "[PARSE_EPUB] NULL filepath");
        return NULL;
    }

    log_message(config, "DEBUG", "[PARSE_EPUB] Opening: %s", filepath);

    struct archive* a;
    struct archive_entry* entry;
    BookMeta* meta = NULL;
    char* container_xml = NULL;
    char* content_opf_path = NULL;
    char* content_opf = NULL;
    int r;

    // 1. Открываем EPUB как ZIP архив
    a = archive_read_new();
    if (!a) {
        log_message(config, "ERROR",
            "[PARSE_EPUB] Failed to create archive object");
        return NULL;
    }

    archive_read_support_format_zip(a);
    archive_read_support_filter_all(a);

    r = archive_read_open_filename(a, filepath, 10240);
    if (r != ARCHIVE_OK) {
        log_message(config, "ERROR", "[PARSE_EPUB] Cannot open file: %s",
            archive_error_string(a));
        archive_read_free(a);
        return NULL;
    }

    // 2. Ищем container.xml в META-INF/
    int found_container = 0;
    while (archive_read_next_header(a, &entry) == ARCHIVE_OK) {
        const char* filename = archive_entry_pathname(entry);
        if (!filename) {
            archive_read_data_skip(a);
            continue;
        }

        if (strstr(filename, "META-INF/container.xml") || strcmp(filename, "container.xml") == 0) {

            size_t size = archive_entry_size(entry);
            if (size > 0 && size < 65536) { // Максимум 64KB для container.xml
                container_xml = malloc(size + 1);
                if (container_xml) {
                    la_ssize_t bytes_read = archive_read_data(a, container_xml, size);
                    if (bytes_read == (la_ssize_t)size) {
                        container_xml[size] = '\0';
                        found_container = 1;
                        log_message(config, "DEBUG", "[PARSE_EPUB] Found container.xml");
                    } else {
                        log_message(config, "WARNING",
                            "[PARSE_EPUB] Failed to read container.xml");
                        free(container_xml);
                        container_xml = NULL;
                    }
                }
            }
            archive_read_data_skip(a);
            break;
        }
        archive_read_data_skip(a);
    }

    if (!found_container || !container_xml) {
        log_message(config, "WARNING", "[PARSE_EPUB] No container.xml found");
        archive_read_free(a);
        return NULL;
    }

    // 3. Извлекаем путь к OPF файлу из container.xml
    content_opf_path = extract_xml_attribute(container_xml, "rootfile", "full-path");
    free(container_xml);

    if (!content_opf_path) {
        log_message(config, "WARNING",
            "[PARSE_EPUB] Could not extract OPF path, trying default");
        content_opf_path = strdup("content.opf");
    }

    log_message(config, "DEBUG", "[PARSE_EPUB] OPF path: %s", content_opf_path);

    // 4. Закрываем архив
    archive_read_free(a);

    // 5. Открываем архив снова для поиска OPF файла
    a = archive_read_new();
    if (!a) {
        log_message(config, "ERROR",
            "[PARSE_EPUB] Failed to create archive object");
        free(content_opf_path);
        return NULL;
    }

    archive_read_support_format_zip(a);
    archive_read_support_filter_all(a);

    r = archive_read_open_filename(a, filepath, 10240);
    if (r != ARCHIVE_OK) {
        log_message(config, "ERROR", "[PARSE_EPUB] Cannot reopen file: %s",
            archive_error_string(a));
        archive_read_free(a);
        free(content_opf_path);
        return NULL;
    }

    // 6. Ищем OPF файл
    int found_content = 0;

    while (archive_read_next_header(a, &entry) == ARCHIVE_OK) {
        const char* filename = archive_entry_pathname(entry);
        if (!filename) {
            archive_read_data_skip(a);
            continue;
        }

        // Проверяем, соответствует ли файл искомому
        if (strcmp(filename, content_opf_path) == 0 || strstr(filename, content_opf_path) != NULL || strstr(filename, ".opf") != NULL) {

            size_t size = archive_entry_size(entry);
            if (size > 0 && size < 1048576) { // Максимум 1MB для OPF
                content_opf = malloc(size + 1);
                if (content_opf) {
                    la_ssize_t bytes_read = archive_read_data(a, content_opf, size);
                    if (bytes_read == (la_ssize_t)size) {
                        content_opf[size] = '\0';
                        found_content = 1;
                        log_message(config, "DEBUG", "[PARSE_EPUB] Found OPF file: %s",
                            filename);
                        break;
                    } else {
                        log_message(config, "WARNING",
                            "[PARSE_EPUB] Failed to read OPF file");
                        free(content_opf);
                        content_opf = NULL;
                    }
                }
            }
        }
        archive_read_data_skip(a);
    }

    archive_read_free(a);
    free(content_opf_path);

    if (!found_content || !content_opf) {
        log_message(config, "WARNING", "[PARSE_EPUB] No OPF file found");
        return NULL;
    }

    // 7. Парсим метаданные из OPF файла
    meta = parse_epub_metadata(content_opf);
    free(content_opf);

    if (!meta) {
        log_message(config, "WARNING", "[PARSE_EPUB] Failed to parse metadata");
        return NULL;
    }

    return meta;
}

BookMeta* parse_epub_from_memory(const char* content, size_t content_size,
    Config* config)
{
    log_message(config, "DEBUG", "[PARSE_EPUB_FROM_MEMORY] Processing %zu bytes",
        content_size);

    if (!content || content_size == 0) {
        log_message(config, "ERROR", "[PARSE_EPUB_FROM_MEMORY] Empty content");
        return NULL;
    }

    // Создаем временный файл с уникальным именем
    char temp_path[] = "/tmp/epub_mem_XXXXXX.epub";
    int fd = mkstemps(temp_path, 5); // 5 = длина ".epub"

    if (fd == -1) {
        // Пробуем в текущей директории
        strcpy(temp_path, "./epub_temp_XXXXXX.epub");
        fd = mkstemps(temp_path, 5);
    }

    if (fd == -1) {
        log_message(config, "ERROR",
            "[PARSE_EPUB_FROM_MEMORY] Cannot create temp file");
        return NULL;
    }

    log_message(config, "DEBUG", "[PARSE_EPUB_FROM_MEMORY] Temp file: %s",
        temp_path);

    // Пишем данные в временный файл
    ssize_t written = write(fd, content, content_size);
    if (written != (ssize_t)content_size) {
        log_message(config, "ERROR",
            "[PARSE_EPUB_FROM_MEMORY] Write failed: wrote %zd of %zu bytes",
            written, content_size);
        close(fd);
        unlink(temp_path);
        return NULL;
    }

    close(fd);

    // Парсим EPUB из временного файла
    BookMeta* meta = parse_epub(temp_path, config);

    // Удаляем временный файл
    unlink(temp_path);

    if (meta) {
        log_message(config, "DEBUG", "[PARSE_EPUB_FROM_MEMORY] Success!");
    } else {
        log_message(config, "WARNING", "[PARSE_EPUB_FROM_MEMORY] Failed to parse");
    }

    return meta;
}

/**
 * Извлекает значение атрибута 'content' из тега <meta>,
 * у которого атрибут 'name' (или 'property') равен target_name
 * Поддерживает как EPUB 2 (name=) так и EPUB 3 (property=)
 */
char* extract_xml_meta_by_name(const char* xml, const char* target_name)
{
    if (!xml || !target_name)
        return NULL;

    const char* search_start = xml;

    while ((search_start = strstr(search_start, "<meta")) != NULL) {
        // Находим конец открывающего тега
        const char* tag_end = strchr(search_start, '>');
        if (!tag_end)
            break;

        // Проверяем, есть ли в этом теге нужный name/property
        int found_name = 0;
        const char* name_attr = strstr(search_start, "name=\"");
        const char* prop_attr = strstr(search_start, "property=\"");

        if (name_attr && name_attr < tag_end) {
            name_attr += 6; // пропускаем 'name="'
            const char* name_end = strchr(name_attr, '"');
            if (name_end && name_end < tag_end) {
                size_t name_len = name_end - name_attr;
                if (name_len == strlen(target_name) && strncmp(name_attr, target_name, name_len) == 0) {
                    found_name = 1;
                }
            }
        } else if (prop_attr && prop_attr < tag_end) {
            prop_attr += 10; // пропускаем 'property="'
            const char* prop_end = strchr(prop_attr, '"');
            if (prop_end && prop_end < tag_end) {
                size_t prop_len = prop_end - prop_attr;
                if (prop_len == strlen(target_name) && strncmp(prop_attr, target_name, prop_len) == 0) {
                    found_name = 1;
                }
            }
        }

        if (found_name) {
            // Ищем атрибут content
            const char* content_attr = strstr(search_start, "content=\"");
            if (content_attr && content_attr < tag_end) {
                content_attr += 9; // пропускаем 'content="'
                const char* content_end = strchr(content_attr, '"');
                if (content_end && content_end < tag_end) {
                    size_t content_len = content_end - content_attr;
                    char* value = malloc(content_len + 1);
                    if (value) {
                        strncpy(value, content_attr, content_len);
                        value[content_len] = '\0';
                        char* decoded = decode_html_entities(value);
                        if (decoded) {
                            free(value);
                            value = decoded;
                        }
                        return value;
                    }
                }
            }
            // EPUB 3: значение может быть между тегами <meta
            // property="...">value</meta>
            else {
                const char* value_start = tag_end + 1;
                const char* value_end = strstr(value_start, "</meta>");
                if (value_end) {
                    size_t value_len = value_end - value_start;
                    // Убираем пробелы по краям
                    while (value_len > 0 && isspace((unsigned char)value_start[value_len - 1]))
                        value_len--;
                    while (value_len > 0 && isspace((unsigned char)*value_start)) {
                        value_start++;
                        value_len--;
                    }

                    if (value_len > 0) {
                        char* value = malloc(value_len + 1);
                        if (value) {
                            strncpy(value, value_start, value_len);
                            value[value_len] = '\0';
                            char* decoded = decode_html_entities(value);
                            if (decoded) {
                                free(value);
                                value = decoded;
                            }
                            return value;
                        }
                    }
                }
            }
        }

        search_start = tag_end + 1;
    }

    return NULL;
}

// ============================================================
// ПАРСИНГ PDF-МЕТАДАННЫХ (title/author/series/publisher/year)
// ============================================================
// Подсмотрено на github...
// Источники по приоритету:
//   1) Info-словарь PDF (/Title, /Author): литеральные строки с экранированием,
//      hex-строки <FEFF...> (UTF-16BE). Часто пусты или "untitled".
//   2) Текст первых страниц (pdftotext):
//      а) обложка - разреженные UPPERCASE-строки («С Е Р Г Е Й»);
//      б) imprint - «Фамилия, Имя Отчество.», «Название / …»,
//         «- Город : Изд-во, год. - (Серия)».
//   3) Имя файла (подчёркивания -> пробелы).
// ============================================================

/* Декодирует один code point UTF-8; возвращает длину в байтах (1-4). */
static int pdf_utf8_decode(const char* s, size_t max_len, unsigned int* out)
{
    const unsigned char* p = (const unsigned char*)s;
    if (max_len == 0) {
        *out = 0;
        return 0;
    }
    unsigned char c = p[0];
    if (c < 0x80) {
        *out = c;
        return 1;
    }
    unsigned int len, val;
    if ((c & 0xE0) == 0xC0 && max_len >= 2) {
        len = 2;
        val = c & 0x1F;
    } else if ((c & 0xF0) == 0xE0 && max_len >= 3) {
        len = 3;
        val = c & 0x0F;
    } else if ((c & 0xF8) == 0xF0 && max_len >= 4) {
        len = 4;
        val = c & 0x07;
    } else {
        *out = c; /* повреждённый байт вернём как есть */
        return 1;
    }
    for (unsigned int i = 1; i < len; i++) {
        if ((p[i] & 0xC0) != 0x80) {
            *out = c;
            return 1;
        }
        val = (val << 6) | (p[i] & 0x3F);
    }
    *out = val;
    return (int)len;
}

/* Кодирует code point в UTF-8; возвращает число байт (1-4). */
static int pdf_utf8_encode(unsigned int cp, char* out)
{
    if (cp < 0x80) {
        out[0] = (char)cp;
        return 1;
    }
    if (cp < 0x800) {
        out[0] = (char)(0xC0 | (cp >> 6));
        out[1] = (char)(0x80 | (cp & 0x3F));
        return 2;
    }
    if (cp < 0x10000) {
        out[0] = (char)(0xE0 | (cp >> 12));
        out[1] = (char)(0x80 | ((cp >> 6) & 0x3F));
        out[2] = (char)(0x80 | (cp & 0x3F));
        return 3;
    }
    out[0] = (char)(0xF0 | (cp >> 18));
    out[1] = (char)(0x80 | ((cp >> 12) & 0x3F));
    out[2] = (char)(0x80 | ((cp >> 6) & 0x3F));
    out[3] = (char)(0x80 | (cp & 0x3F));
    return 4;
}

static int pdf_is_upper_cp(unsigned int cp)
{
    return (cp >= 'A' && cp <= 'Z') || (cp >= 0x0410 && cp <= 0x042F) || cp == 0x0401; /* Ё */
}

static int pdf_is_lower_cp(unsigned int cp)
{
    return (cp >= 'a' && cp <= 'z') || (cp >= 0x0430 && cp <= 0x044F) || cp == 0x0451; /* ё */
}

static int pdf_is_alpha_cp(unsigned int cp)
{
    return pdf_is_upper_cp(cp) || pdf_is_lower_cp(cp);
}

static unsigned int pdf_to_lower_cp(unsigned int cp)
{
    if (cp >= 'A' && cp <= 'Z')
        return cp + ('a' - 'A');
    if (cp >= 0x0410 && cp <= 0x042F)
        return cp + 0x20;
    if (cp == 0x0401)
        return 0x0451;
    return cp;
}

static unsigned int pdf_to_upper_cp(unsigned int cp)
{
    if (cp >= 'a' && cp <= 'z')
        return cp - ('a' - 'A');
    if (cp >= 0x0430 && cp <= 0x044F)
        return cp - 0x20;
    if (cp == 0x0451)
        return 0x0401;
    return cp;
}

/* Служебные слова (в нижнем регистре, code points), которые в заголовке
   пишутся со строчной: «…стихотворений и поэм в одном томе…». */
static const unsigned int PDF_SMALL_WORDS[][4] = {
    { 0x0418 }, /* И  */
    { 0x0412 }, /* В  */
    { 0x041E }, /* О  */
    { 0x0421 }, /* С  */
    { 0x0423 }, /* У  */
    { 0x041A }, /* К  */
    { 0x041D, 0x0410 }, /* НА */
    { 0x041E, 0x0422 }, /* ОТ */
    { 0x0418, 0x0417 }, /* ИЗ */
    { 0x0414, 0x041E }, /* ДО */
    { 0x041F, 0x041E }, /* ПО */
    { 0x0417, 0x0410 }, /* ЗА */
};

/* «РЖАНОЙ ХЛЕБ» -> «Ржаной хлеб»; служебные слова не в начале - строчные. */
static char* pdf_titlecase_utf8(const char* src)
{
    if (!src)
        return NULL;
    size_t n = strlen(src);
    char* out = malloc(n * 4 + 8);
    if (!out)
        return NULL;
    size_t o = 0, i = 0;
    int first_word_len = 0; /* счётчик букв при первом слове */
    while (i < n) {
        unsigned int cp;
        int dl = pdf_utf8_decode(src + i, n - i, &cp);
        if (dl <= 0)
            break;
        if (pdf_is_alpha_cp(cp)) {
            /* собрать слово целиком (максимум 32 code points) */
            unsigned int word[32];
            size_t wlen = 0;
            while (i < n && wlen < 32) {
                int wdl = pdf_utf8_decode(src + i, n - i, &cp);
                if (wdl <= 0)
                    break;
                if (!pdf_is_alpha_cp(cp))
                    break;
                word[wlen++] = cp;
                i += (size_t)wdl;
            }
            /* маленькое слово? (не первое в заголовке) */
            int is_small = (first_word_len > 0) && (wlen <= 3);
            if (is_small) {
                int matched = 0;
                const size_t nwords = sizeof(PDF_SMALL_WORDS) / sizeof(PDF_SMALL_WORDS[0]);
                for (size_t w = 0; w < nwords && !matched; w++) {
                    const unsigned int* sm = PDF_SMALL_WORDS[w];
                    size_t sm_len = 0;
                    while (sm_len < 4 && sm[sm_len])
                        sm_len++;
                    if (sm_len != wlen)
                        continue;
                    matched = 1;
                    for (size_t q = 0; q < wlen && matched; q++)
                        if (pdf_to_lower_cp(word[q]) != pdf_to_lower_cp(sm[q]))
                            matched = 0;
                }
                is_small = matched;
            }
            for (size_t q = 0; q < wlen; q++) {
                if (is_small) {
                    cp = pdf_to_lower_cp(word[q]);
                } else {
                    cp = (q == 0) ? pdf_to_upper_cp(word[q]) : pdf_to_lower_cp(word[q]);
                }
                o += (size_t)pdf_utf8_encode(cp, out + o);
            }
            first_word_len = first_word_len > 0 ? first_word_len : 1;
            first_word_len += wlen; /* слово собрано */
            continue;
        }
        o += (size_t)pdf_utf8_encode(cp, out + o);
        i += (size_t)dl;
    }
    out[o] = '\0';
    return out;
}

/* Подчёркивания/точки-подчёркивания в пробелы (для варианта по имени файла). */
static void pdf_replace_char(char* s, char from, char to)
{
    for (; s && *s; s++)
        if (*s == from)
            *s = to;
}

/* Копия фрагмента, обрезанного по краям (пробелы, ';' , '.' не нужны). */
static char* pdf_trim_dup(const char* s, size_t len)
{
    while (len > 0 && (isspace((unsigned char)*s) || *s == ';' || *s == ',' || *s == ')'))
        s++, len--;
    while (len > 0 && (isspace((unsigned char)s[len - 1]) || s[len - 1] == ',' || s[len - 1] == ';' || s[len - 1] == ')'))
        len--;
    if (len == 0)
        return NULL;
    char* out = malloc(len + 1);
    if (!out)
        return NULL;
    memcpy(out, s, len);
    out[len] = '\0';
    return out;
}

/* Всякий мусор «untitled»/без букв - NULL (освобождаем строку). */
static char* pdf_expect_book_string(char* s)
{
    if (!s)
        return NULL;
    if (strcasecmp(s, "untitled") == 0 || strcasecmp(s, "unknown") == 0 || strcasecmp(s, "unknown title") == 0) {
        free(s);
        return NULL;
    }
    /* Служебные строки от сканеров/OCR/PDF-генераторов */
    if (strcasestr(s, "СКАНИРОВАНИЕ") || strcasestr(s, "ОТСКАНИРОВАНО") || strcasestr(s, "SCANNING") || strcasestr(s, "SCANNED") || strcasestr(s, "ОГЛАВЛЕНИЕ") || strcasestr(s, "СОДЕРЖАНИЕ") || strcasestr(s, "TABLE OF CONTENTS")) {
        free(s);
        return NULL;
    }

    size_t total_len = strlen(s);
    if (total_len < 4) { /* «Не», «Да», «Об» - 4 байта или меньше */
        free(s);
        return NULL;
    }
    if (strcasecmp(s, "Не") == 0 || strcasecmp(s, "Да") == 0 || strcasecmp(s, "Об") == 0 || strcasecmp(s, "Из") == 0) {
        free(s);
        return NULL;
    }

    size_t i = 0, n = total_len;
    int letters = 0;
    while (i < n) {
        unsigned int cp;
        int len = pdf_utf8_decode(s + i, n - i, &cp);
        if (len <= 0)
            break;
        if (pdf_is_alpha_cp(cp))
            letters++;
        i += (size_t)len;
    }
    if (letters < 3) {
        free(s);
        return NULL;
    }
    return s;
}

/* Нормализация автора.
   mode 0: обложка - "СЕРГЕЙ КИРИЛЛОВ" (фамилия - последнее слово)
           или одиночная строка-фамилия.
   mode 1: imprint - "Маяковский, Владимир Владимирович." (фамилия до запятой).
   Результат: «Кириллов С.» / «Маяковский В. В.» - стиль как в fb2. */
static char* pdf_normalize_author(const char* raw, int mode)
{
    if (!raw || !*raw)
        return NULL;
    char* work = pdf_trim_dup(raw, strlen(raw));
    if (!work)
        return NULL;
    pdf_replace_char(work, '\n', ' ');
    pdf_replace_char(work, '\t', ' ');

    char surname[256] = { 0 };
    unsigned int initials_cp[8];
    int n_init = 0;

    if (mode == 1) {
        const char* comma = strchr(work, ',');
        if (comma) {
            size_t sl = (size_t)(comma - work);
            while (sl > 0 && isspace((unsigned char)work[sl - 1]))
                sl--;
            if (sl > 0) {
                size_t copy = sl < sizeof(surname) - 1 ? sl : sizeof(surname) - 1;
                memcpy(surname, work, copy);
                surname[copy] = '\0';
            }
            const char* names = comma + 1;
            while (*names && isspace((unsigned char)*names))
                names++;
            while (*names && n_init < 8) {
                /* Пропуск до заглавной буквы в code points (кириллица многобайтна);
                   строчная буква = имена закончились */
                unsigned cp;
                int dl = pdf_utf8_decode(names, strlen(names), &cp);
                if (dl <= 0)
                    break;
                if (isspace((int)cp) || cp == '.' || cp == ',') {
                    names += (size_t)dl;
                    continue;
                }
                if (!pdf_is_upper_cp(cp))
                    break;
                initials_cp[n_init++] = cp;
                /* до конца слова */
                while (*names) {
                    dl = pdf_utf8_decode(names, strlen(names), &cp);
                    if (dl <= 0)
                        break;
                    if (isspace((int)cp) || cp == '.')
                        break;
                    if (!pdf_is_alpha_cp(cp) && cp != '-') {
                        n_init = 0; /* чуждый символ - это не имя */
                        break;
                    }
                    names += (size_t)dl;
                }
                if (n_init == 0)
                    break;
                while (*names == ' ' || *names == '.')
                    names++;
                if (!*names)
                    break;
            }
        }
    } else {
        /* обложка: слова по порядку; фамилия - последнее слово */
        char* words[8] = { NULL };
        int nw = 0;
        char* sp = NULL;
        for (char* tok = strtok_r(work, " ", &sp); tok && nw < 8;
            tok = strtok_r(NULL, " ", &sp)) {
            words[nw++] = tok;
        }
        if (nw == 1) {
            /* Одно слово на обложке - почти всегда название, не фамилия. */
            free(work);
            return NULL;
        } else {
            const char* sn = words[nw - 1];
            if (sn && sn[0]) {
                size_t sl = strlen(sn);
                size_t copy = sl < sizeof(surname) - 1 ? sl : sizeof(surname) - 1;
                memcpy(surname, sn, copy);
                surname[copy] = '\0';
            }
            /* инициалы из слов перед фамилией - первый code point каждого слова */
            for (int i = 0; i < nw - 1 && n_init < 8; i++) {
                if (words[i] && words[i][0]) {
                    unsigned cp;
                    int dl = pdf_utf8_decode(words[i], strlen(words[i]), &cp);
                    if (dl > 0 && pdf_is_alpha_cp(cp))
                        initials_cp[n_init++] = pdf_to_upper_cp(cp);
                }
            }
        }
    }

    if (!surname[0]) {
        free(work);
        return NULL;
    }
    size_t buf_len = sizeof(surname) + 32;
    char* out = malloc(buf_len);
    if (!out) {
        free(work);
        return NULL;
    }
    char* tc = pdf_titlecase_utf8(surname);
    snprintf(out, buf_len, "%s", tc ? tc : "");
    free(tc);
    size_t L = strlen(out);
    for (int i = 0; i < n_init && L + 8 < buf_len; i++) {
        out[L++] = ' ';
        L += (size_t)pdf_utf8_encode(initials_cp[i], out + L);
        out[L++] = '.';
    }
    out[L] = '\0';
    free(work);
    if (!out[0]) {
        free(out);
        return NULL;
    }
    return out;
}

static void pdf_collapse_spaced(char* s)
{
    int singles = 0, tokens = 0;
    const char* p = s;
    size_t n = strlen(s);
    while (p < s + n) {
        while (*p == ' ')
            p++;
        if (!*p)
            break;
        const char* start = p;
        while (*p && *p != ' ')
            p++;
        tokens++;
        unsigned cp;
        int dl = pdf_utf8_decode(start, (size_t)(p - start), &cp);
        if (dl == (int)(p - start))
            singles++;
    }
    if (tokens >= 3 && singles >= (tokens >= 5 ? tokens - 1 : 3)) {
        char *w = s, *r = s;
        while (*r) {
            if (*r != ' ')
                *w++ = *r;
            r++;
        }
        *w = '\0';
    }
}

/* Строка заглавными буквами (без цифр), как на обложках. */
static int pdf_is_cover_line(const char* s)
{
    int letters = 0;
    size_t i = 0, n = strlen(s);
    while (i < n) {
        unsigned int cp;
        int len = pdf_utf8_decode(s + i, n - i, &cp);
        if (len <= 0)
            break;
        if (pdf_is_alpha_cp(cp)) {
            letters++;
            if (!pdf_is_upper_cp(cp))
                return 0;
        } else if (!(cp == ' ' || cp == '-' || cp == '!' || cp == '?' || cp == '.' || cp == ',') && !(cp >= 0x0301 && cp <= 0x036F)) {
            return 0; /* цифры/прочее запрещены на обложечной строке */
        }
        i += (size_t)len;
    }
    return letters >= 3;
}

static int pdf_line_matches_any(const char* s, const char* const* list)
{
    for (int i = 0; list[i]; i++)
        if (strcasestr(s, list[i]))
            return 1;
    return 0;
}

/* --- Info-словарь: /Key (literal) или /Key <hex> --- */
static char* pdf_info_lookup(const char* buf, size_t len, const char* key)
{
    const size_t klen = strlen(key);
    const char* end = buf + len;
    const char* p = buf;
    while (p < end - klen) {
        const char* hit = memchr(p, '/', (size_t)(end - p));
        if (!hit || hit + klen >= end)
            break;
        if (memcmp(hit, key, klen) == 0) {
            const char* v = hit + klen;
            while (v < end && (*v == ' ' || *v == '\n' || *v == '\r' || *v == '\t'))
                v++;
            if (v < end && *v == '(') {
                v++;
                char* out = malloc(1024);
                if (!out)
                    return NULL;
                size_t o = 0;
                int depth = 1;
                while (v < end && depth > 0 && o < 1000) {
                    char c = *v++;
                    if (c == '\\') {
                        if (v >= end)
                            break;
                        char e = *v++;
                        if (e == 'n')
                            out[o++] = '\n';
                        else if (e == 't')
                            out[o++] = '\t';
                        else if (e >= '0' && e <= '7') {
                            int oct = e - '0';
                            if (v < end && *v >= '0' && *v <= '7')
                                oct = oct * 8 + (*v++ - '0');
                            if (v < end && *v >= '0' && *v <= '7')
                                oct = oct * 8 + (*v++ - '0');
                            out[o++] = (char)oct;
                        } else
                            out[o++] = e; /* \( \) \\ и прочее */
                    } else if (c == '(') {
                        depth++;
                    } else if (c == ')') {
                        if (--depth == 0)
                            break;
                    } else {
                        out[o++] = c;
                    }
                }
                out[o] = '\0';
                if (o == 0) {
                    free(out);
                    return NULL;
                }
                if (o >= 2 && (unsigned char)out[0] == 0xFE && (unsigned char)out[1] == 0xFF) {
                    /* UTF-16BE с BOM: convert_string_encoding возвращает уже
                       выделенную строку... */
                    char* u = convert_string_encoding(out + 2, "UTF-16BE", "UTF-8");
                    free(out);
                    if (u && u[0])
                        return u;
                    free(u);
                    return NULL;
                }
                return out; /* PDFDocEncoding ~ Latin-1, читаем как есть */
            }
            if (v < end && *v == '<') {
                v++;
                char hex[4096];
                size_t h = 0;
                while (v < end && *v != '>' && h < sizeof(hex) - 1) {
                    char c = *v++;
                    if (!isspace((unsigned char)c))
                        hex[h++] = (char)toupper((unsigned char)c);
                }
                hex[h] = '\0';
                if (h < 2)
                    return NULL;
                size_t bytes = h / 2;
                unsigned char* raw = malloc(bytes + 1);
                if (!raw)
                    return NULL;
                for (size_t q = 0; q < bytes; q++) {
                    unsigned val = 0;
                    for (int nib = 0; nib < 2; nib++) {
                        char c = hex[q * 2 + nib];
                        unsigned d = c >= '0' && c <= '9' ? (unsigned)(c - '0')
                            : c >= 'A' && c <= 'F'        ? (unsigned)(c - 'A' + 10)
                                                          : 0;
                        val = (val << 4) | d;
                    }
                    raw[q] = (unsigned char)val;
                }
                raw[bytes] = '\0';
                char* u = NULL;
                if (bytes >= 2 && raw[0] == 0xFE && raw[1] == 0xFF)
                    u = convert_string_encoding((const char*)raw + 2, "UTF-16BE",
                        "UTF-8");
                else
                    u = convert_string_encoding((const char*)raw, "UTF-16BE", "UTF-8");
                free(raw);
                if (u && u[0])
                    return u;
                free(u);
                return NULL;
            }
            /* значение не строка - ищем следующее вхождение */
            p = hit + klen;
            continue;
        }
        p = hit + 1;
    }
    return NULL;
}

/* pdftotext -f F -l L "path" - через fork/execvp (без shell). */
static char* pdf_run_pdftotext(const char* path, int first, int last)
{
    int fds[2];
    if (pipe(fds) != 0)
        return NULL;
    pid_t pid = fork();
    if (pid < 0) {
        close(fds[0]);
        close(fds[1]);
        return NULL;
    }
    if (pid == 0) {
        dup2(fds[1], STDOUT_FILENO);
        close(fds[0]);
        close(fds[1]);
        {
            int devnull = open("/dev/null", O_WRONLY);
            if (devnull >= 0) {
                dup2(devnull, STDERR_FILENO);
                close(devnull);
            }
        }
        char fs[16], ls[16];
        snprintf(fs, sizeof(fs), "%d", first);
        snprintf(ls, sizeof(ls), "%d", last);
        char* argv[] = { (char*)"pdftotext", (char*)"-f", fs,
            (char*)"-l", ls, (char*)"-q",
            (char*)path, (char*)"-", NULL };
        execvp("pdftotext", argv);
        _exit(127);
    }
    close(fds[1]);

    size_t cap = 16384, len = 0;
    char* out = malloc(cap);
    if (!out) {
        close(fds[0]);
        kill(pid, SIGKILL);
        waitpid(pid, NULL, 0);
        return NULL;
    }

    int fl = fcntl(fds[0], F_GETFL, 0);
    if (fl >= 0)
        fcntl(fds[0], F_SETFL, fl | O_NONBLOCK);

    int pages = last - first + 1;
    if (pages < 1)
        pages = 1;
    int timeout_sec = 10 + pages * 2;

    struct timespec start;
    clock_gettime(CLOCK_MONOTONIC, &start);

    int timed_out = 0;
    for (;;) {
        struct timespec now;
        clock_gettime(CLOCK_MONOTONIC, &now);
        long elapsed_ms = (now.tv_sec - start.tv_sec) * 1000L + (now.tv_nsec - start.tv_nsec) / 1000000L;
        long remaining_ms = (long)timeout_sec * 1000L - elapsed_ms;
        if (remaining_ms <= 0) {
            timed_out = 1;
            break;
        }

        struct pollfd pfd;
        pfd.fd = fds[0];
        pfd.events = POLLIN;
        pfd.revents = 0;
        long poll_ms = remaining_ms > 1000 ? 1000 : remaining_ms;
        int pr = poll(&pfd, 1, (int)poll_ms);
        if (pr < 0) {
            if (errno == EINTR)
                continue;
            break;
        }
        if (pr == 0)
            continue;

        if (len + 1 >= cap) {
            if (cap >= 64 * 1024 * 1024) {
                free(out);
                out = NULL;
                break;
            }
            cap *= 2;
            char* tmp = realloc(out, cap);
            if (!tmp) {
                free(out);
                out = NULL;
                break;
            }
            out = tmp;
        }
        ssize_t r = read(fds[0], out + len, cap - len - 1);
        if (r < 0) {
            if (errno == EAGAIN || errno == EINTR)
                continue;
            break;
        }
        if (r == 0)
            break; /* EOF */
        len += (size_t)r;
    }
    close(fds[0]);

    int st = 0;
    int missing_cmd = 0;
    if (timed_out) {
        kill(pid, SIGKILL);
        waitpid(pid, &st, 0);
    } else {
        pid_t wr = waitpid(pid, &st, 0);
        if (wr != pid) {
            free(out);
            return NULL;
        }
        if (WIFEXITED(st) && WEXITSTATUS(st) == 127)
            missing_cmd = 1;
    }

    if (missing_cmd) {
        static int logged = 0;
        if (!logged) {
            fprintf(stderr, "WARNING: pdftotext not found in PATH; "
                            "PDF text-based metadata extraction disabled.\n");
            logged = 1;
        }
    }
    if (timed_out) {
        static int logged_to = 0;
        if (logged_to < 5) {
            fprintf(stderr, "WARNING: pdftotext timed out on %s (pages %d-%d)\n",
                path, first, last);
            logged_to++;
        }
    }

    if (!out || len == 0 || timed_out || !WIFEXITED(st) || WEXITSTATUS(st) != 0) {
        free(out);
        return NULL;
    }
    out[len] = '\0';
    return out;
}

/* Обложечные/городские стоп-наименования. */
static const char* const PDF_COVER_STOP[] = {
    "МОСКВА", "САНКТ-ПЕТЕРБУРГ", "СПБ", "МИНСК", "КИЕВ", "ИЗДАТЕЛЬ", "ПИТЕР",
    /* служебные страницы сканов */
    "СКАНИРОВАНИЕ", "ОТСКАНИРОВАНО", "ОГЛАВЛЕНИЕ", "СОДЕРЖАНИЕ", "ВВЕДЕНИЕ",
    "ВСТУПЛЕНИЕ", "ПРЕДИСЛОВИЕ", "АННОТАЦИЯ", "ПРОДОЛЖЕНИЕ", "КОНЕЦ", "СЕРИЯ",
    "КНИГА", "ТОМ", "ЧАСТЬ", NULL
};

/* Разбор текста первых страниц: обложка или нет. */
static void pdf_debug_lines(const char* const* lines, int nlines);

static void pdf_parse_text(BookMeta* meta, const char* text)
{
    if (!text)
        return;

    if (getenv("PDFPARSE_DEBUG")) {
        fprintf(stderr, "=== PDFPARSE text (%zu bytes) ===\n%s\n=== END ===\n",
            strlen(text), text);
    }

    char* lines[512];
    int nlines = 0;
    const char* start = text;
    while (start && nlines < 512) {
        const char* nl = strchr(start, '\n');
        size_t l = nl ? (size_t)(nl - start) : strlen(start);
        while (l > 0 && (start[l - 1] == '\r' || isspace((unsigned char)start[l - 1])))
            l--;
        const char* s0 = start;
        size_t l0 = l;
        while (l0 > 0 && isspace((unsigned char)*s0)) {
            s0++;
            l0--;
        }
        if (l0 > 0) {
            char* ln = malloc(l0 + 1);
            if (!ln)
                break;
            memcpy(ln, s0, l0);
            ln[l0] = '\0';
            pdf_collapse_spaced(ln);
            lines[nlines++] = ln;
        }
        if (!nl)
            break;
        start = nl + 1;
    }
    pdf_debug_lines((const char* const*)lines, nlines);
    int scan_last = nlines < 60 ? nlines : 60;

    /* --- Обложка: много однословных строк заглавными --- */
    char author_raw[512] = { 0 };
    int t = 0;
    while (t < scan_last && pdf_is_cover_line(lines[t]) && !pdf_line_matches_any(lines[t], PDF_COVER_STOP)) {
        int words = 0;
        for (const char* p = lines[t]; *p;) {
            while (*p == ' ')
                p++;
            if (!*p)
                break;
            words++;
            while (*p && *p != ' ')
                p++;
        }
        if (words != 1)
            break; /* многословная строка - вероятно название */
        if (author_raw[0])
            strncat(author_raw, " ", sizeof(author_raw) - strlen(author_raw) - 1);
        strncat(author_raw, lines[t], sizeof(author_raw) - strlen(author_raw) - 1);
        t++;
    }
    if (author_raw[0] && !meta->author) {
        /* у обложки «Имя Фамилия» - фамилия последняя, инициал - из первого слова,
         * но не факт
         */
        char* a = pdf_normalize_author(author_raw, 0);
        if (a)
            meta->author = a;
    }
    if (getenv("PDFPARSE_DEBUG"))
        fprintf(stderr, "[DBG] cover: t=%d author_raw='%s' -> author='%s'\n", t,
            author_raw, meta->author ? meta->author : "(null)");

    if (meta->author && t < scan_last && meta->title == NULL && pdf_is_cover_line(lines[t]) && !pdf_line_matches_any(lines[t], PDF_COVER_STOP)) {
        /* Собираем весь кластер uppercase-строк в один title */
        char title_cover[1024] = { 0 };
        int t2 = t;
        while (t2 < scan_last && pdf_is_cover_line(lines[t2]) && !pdf_line_matches_any(lines[t2], PDF_COVER_STOP)) {
            if (title_cover[0])
                strncat(title_cover, " ",
                    sizeof(title_cover) - strlen(title_cover) - 1);
            strncat(title_cover, lines[t2],
                sizeof(title_cover) - strlen(title_cover) - 1);
            t2++;
            /* останавливаемся, если следующая строка - серия (короткая) или
               не uppercase */
            if (t2 >= scan_last || !pdf_is_cover_line(lines[t2]))
                break;
            /* если следующая строка уже начинается с lowercase - тоже стоп */
        }
        meta->title = pdf_titlecase_utf8(title_cover);
        t = t2;
    }

    /* издательство: «ИЗДАТЕЛЬСТВО / АСТ» или строка-город + след. строка */
    for (int i = t; i < scan_last && !meta->publisher; i++) {
        if (!pdf_is_cover_line(lines[i]))
            continue;
        if (pdf_line_matches_any(lines[i], PDF_COVER_STOP) && strcasestr(lines[i], "ИЗДАТЕЛЬ")) {
            if (i + 1 < nlines && pdf_is_cover_line(lines[i + 1]) && !pdf_line_matches_any(lines[i + 1], PDF_COVER_STOP)) {
                meta->publisher = strdup(lines[i + 1]); /* АСТ, издатель, оставляем заглавными */
            }
        }
    }

    /* --- Imprint: «Фамилия, Имя Отчество.» --- */
    for (int i = 0; i < (nlines < 100 ? nlines : 100); i++) {
        const char* ln = lines[i];
        const char* comma = strchr(ln, ',');
        if (!comma || comma == ln)
            continue;
        /* перед запятой только буквы/пробелы (фамилия) - в code points,
           кириллица многобайтна */
        int ok = 1;
        {
            const char* q = ln;
            while (q < comma) {
                unsigned cp;
                int dl = pdf_utf8_decode(q, (size_t)(comma - q), &cp);
                if (dl <= 0) {
                    ok = 0;
                    break;
                }
                if (!pdf_is_alpha_cp(cp) && !isspace((int)cp) && cp != '-') {
                    ok = 0;
                    break;
                }
                q += (size_t)dl;
            }
        }
        if (!ok)
            continue;
        /* Фамилия должна начинаться с ЗАГЛАВНОЙ буквы - отфильтруем
           «в этом есть,» и прочий текст. */
        {
            unsigned cp;
            int dl = pdf_utf8_decode(ln, (size_t)(comma - ln), &cp);
            if (dl <= 0 || !pdf_is_upper_cp(cp))
                continue;
        }
        const char* names = comma + 1;
        while (*names == ' ')
            names++;
        const char* dot = strchr(names, '.');
        if (!dot || dot == names)
            continue;
        /* Имена после запятой: каждое слово с заглавной; максимум 4 слова.
         */
        {
            const char* q = comma + 1;
            int words = 0;
            int in_word = 0;
            int all_ok = 1;
            while (q < dot && all_ok) {
                unsigned cp;
                int dl = pdf_utf8_decode(q, (size_t)(dot - q), &cp);
                if (dl <= 0) {
                    all_ok = 0;
                    break;
                }
                if (isspace((int)cp)) {
                    in_word = 0;
                } else {
                    if (!in_word) {
                        words++;
                        in_word = 1;
                        if (words > 4) {
                            all_ok = 0;
                            break;
                        }
                        if (!pdf_is_upper_cp(cp)) {
                            all_ok = 0;
                            break;
                        }
                    } else if (!pdf_is_alpha_cp(cp) && cp != '-') {
                        all_ok = 0;
                        break;
                    }
                }
                q += (size_t)dl;
            }
            if (!all_ok || words == 0)
                continue;
        }
        /* кириллица в строке (lead-байты 0xD0/0xD1 или Ё/ё) */
        int has_cyr = 0;
        for (const char* p = ln; *p && !has_cyr; p++)
            if ((unsigned char)*p == 0xD0 || (unsigned char)*p == 0xD1)
                has_cyr = 1;
        if (!has_cyr)
            continue;
        if (getenv("PDFPARSE_DEBUG"))
            fprintf(stderr, "[DBG] imprint line %d: '%s' has_cyr=%d\n", i, ln,
                has_cyr);

        /* автор (перезаписываем - imprint точнее Info) */
        char* raw_author = strndup(ln, (size_t)(dot - ln));
        if (raw_author) {
            char* a = pdf_normalize_author(raw_author, 1);
            free(raw_author);
            if (a) {
                free(meta->author);
                meta->author = a;
            }
        }

        /* название: следующая строка(-и) до « / » или « - » */
        if (meta->title == NULL) {
            char title_buf[2048] = { 0 };
            for (int j = i + 1; j < i + 4 && j < nlines; j++) {
                const char* seg = lines[j];
                const char* cut = strstr(seg, " / ");

                if (cut) {
                    size_t rem = sizeof(title_buf) - strlen(title_buf) - 1;
                    size_t seg_len = (size_t)(cut - seg);
                    if (seg_len > rem)
                        seg_len = rem;
                    strncat(title_buf, seg, seg_len);
                    meta->title = pdf_titlecase_utf8(title_buf);
                    break;
                }

                strncat(title_buf, seg, sizeof(title_buf) - strlen(title_buf) - 1);
                if (strstr(seg, "\xE2\x80\x94")) /* em dash «-» в imprint-строке */
                    break;
                strncat(title_buf, " ", sizeof(title_buf) - strlen(title_buf) - 1);
            }
            if (meta->title && !meta->title[0]) {
                free(meta->title);
                meta->title = NULL;
            }
        }

        /* publisher/год/серия: строки с годом 19xx/20xx вокруг imprint */
        for (int j = i + 1; j < i + 6 && j < nlines; j++) {
            const char* s = lines[j];
            const char* year = NULL;
            for (const char* p = s; *p && !year; p++) {
                if (isdigit((unsigned char)p[0]) && isdigit((unsigned char)p[1]) && isdigit((unsigned char)p[2]) && isdigit((unsigned char)p[3])) {
                    int y = (p[0] - '0') * 1000 + (p[1] - '0') * 100 + (p[2] - '0') * 10 + (p[3] - '0');
                    if (y >= 1820 && y <= 2100)
                        year = p;
                }
            }
            if (!year)
                continue;
            if (!meta->publisher) {
                const char* colon = NULL;
                for (const char* p = s; p < year - 1; p++)
                    if (p[0] == ':' && p[1] == ' ')
                        colon = p;
                if (colon) {
                    const char* pub = colon + 2;
                    const char* pubend = pub;
                    while (*pubend && *pubend != ',' && *pubend != '.')
                        pubend++;
                    char* pv = pdf_trim_dup(pub, (size_t)(pubend - pub));
                    if (pv && strlen(pv) > 1) {
                        meta->publisher = pdf_titlecase_utf8(pv);
                    }
                    free(pv);
                }
            }
            if (!meta->year && atoi(year) >= 1820)
                meta->year = atoi(year);
            if (!meta->series) {
                const char* par = strchr(s, '(');
                if (par) {
                    const char* par_end = strchr(par, ')');
                    if (par_end && par_end - par > 3) {
                        char* sv = pdf_trim_dup(par + 1, (size_t)(par_end - par - 1));
                        if (sv && !strcasestr(sv, "ISBN") && !strcasestr(sv, "с.") && strlen(sv) > 3) {
                            char* tc = pdf_titlecase_utf8(sv);
                            if (tc && strlen(tc) > 2)
                                meta->series = tc;
                            else
                                free(tc);
                        }
                        free(sv);
                    }
                }
            }
            break;
        }
        break; /* только первый imprint-блок */
    }

    /* язык = ru, если в тексте есть кириллица */
    if (!meta->language) {
        for (const char* p = text; *p; p++)
            if ((unsigned char)*p == 0xD0 || (unsigned char)*p == 0xD1) {
                meta->language = strdup("ru");
                break;
            }
    }

    for (int i = 0; i < nlines; i++)
        free(lines[i]);
}

/* Временный трассировщик строк (включается PDFPARSE_DEBUG=1); объявление
   раньше pdf_parse_text, чтобы не ловить implicit declaration. */
static void pdf_debug_lines(const char* const* lines, int nlines)
{
    if (!getenv("PDFPARSE_DEBUG"))
        return;
    fprintf(stderr, "=== PDFPARSE lines (%d) ===\n", nlines);
    int lim = nlines < 60 ? nlines : 60;
    for (int i = 0; i < lim; i++) {
        fprintf(stderr, "%2d:%s%s%s\n", i, lines[i],
            pdf_is_cover_line(lines[i]) ? " [UPPER]" : "",
            pdf_line_matches_any(lines[i], PDF_COVER_STOP) ? " [STOP]" : "");
    }
    fprintf(stderr, "=== END LINES ===\n");
}

BookMeta* parse_pdf(const char* filepath, Config* config)
{
    BookMeta* meta = calloc(1, sizeof(BookMeta));
    if (!meta)
        return NULL;

    /* --- 1) Info-словарь: начало и конец файла --- */
    size_t chunk = 1 << 20;
    unsigned char* buf = malloc(chunk);
    if (buf) {
        FILE* f = fopen(filepath, "rb");
        if (f) {
            size_t got = fread(buf, 1, chunk, f);
            char* it = got ? pdf_info_lookup((const char*)buf, got, "/Author") : NULL;
            char* it_t = got ? pdf_info_lookup((const char*)buf, got, "/Title") : NULL;
            if (fseek(f, -(long)chunk, SEEK_END) == 0) {
                size_t got2 = fread(buf, 1, chunk, f);
                if (got2) {
                    if (!it)
                        it = pdf_info_lookup((const char*)buf, got2, "/Author");
                    if (!it_t)
                        it_t = pdf_info_lookup((const char*)buf, got2, "/Title");
                }
            }
            fclose(f);
            it = pdf_expect_book_string(it);
            it_t = pdf_expect_book_string(it_t);
            if (it) {
                char* a = pdf_normalize_author(it, 1);
                if (a)
                    meta->author = a;
                free(it);
            }
            if (it_t) {
                char* tc = pdf_titlecase_utf8(it_t);
                if (tc)
                    meta->title = tc;
                free(it_t);
            }
        }
        free(buf);
    }

    /* --- 2) Текст первых страниц (обложка + imprint) --- */
    if (!meta->title || !meta->author) {
        char* text = pdf_run_pdftotext(filepath, 1, 8);
        if (text) {
            pdf_parse_text(meta, text);
            free(text);
        }
        if (!meta->title || !meta->author) {
            char* text2 = pdf_run_pdftotext(filepath, 1, 25);
            if (text2) {
                pdf_parse_text(meta, text2);
                free(text2);
            }
        }
    }

    if (!meta->title || !meta->author) {
        const char* fn = strrchr(filepath, '/');
        fn = fn ? fn + 1 : filepath;
        const char* dot = strrchr(fn, '.');
        size_t base_len = dot && dot != fn ? (size_t)(dot - fn) : strlen(fn);
        char* base = strndup(fn, base_len);
        if (base) {
            pdf_replace_char(base, '_', ' ');
            pdf_try_parse_imprint_filename(base, meta);
            free(base);
        }
    }

    /* --- 3) Вариант по имени файла --- */
    if (!meta->title) {
        const char* filename = strrchr(filepath, '/');
        filename = filename ? filename + 1 : filepath;
        const char* dot = strrchr(filename, '.');
        if (dot && dot != filename) {
            meta->title = strndup(filename, (size_t)(dot - filename));
        } else {
            meta->title = strdup(filename);
        }
        pdf_replace_char(meta->title, '_', ' ');
        char* tc = pdf_titlecase_utf8(meta->title);
        if (tc) {
            free(meta->title);
            meta->title = tc;
        }
    }

    if (!meta->author)
        meta->author = strdup("Unknown Author");
    if (!meta->title)
        meta->title = strdup("Unknown Title");

    if (config)
        log_message(config, "DEBUG",
            "[PDF] title='%s' author='%s' series='%s' year=%d",
            meta->title ? meta->title : "(null)",
            meta->author ? meta->author : "(null)",
            meta->series ? meta->series : "(null)", meta->year);

    return meta;
}

int pdf_try_parse_imprint_filename(const char* basename, BookMeta* meta)
{

    const char* seps[16];
    int nsep = 0;
    const char* p = basename;
    while (nsep < 16 && (p = strstr(p, " - ")) != NULL) {
        seps[nsep++] = p;
        p += 3;
    }

    if (nsep == 1) {
        const char* q = seps[0] + 3;
        while (*q) {
            if ((q[0] == ' ' || q[0] == '.') && q[1] == '-' && q[2] != ' ' && q[2] != '\0' && q[2] != '-') {
                seps[nsep++] = q;
                break;
            }
            q++;
        }
    }

    if (nsep < 2)
        return 0;

    int title_end_idx = 0;
    int author_idx = 1;
    int author_ok = 0;
    for (int k = 1; k < nsep; k++) {
        const char* a_start = seps[k - 1] + 3;
        const char* a_end = seps[k];
        int yes = pdf_looks_like_author(a_start, (size_t)(a_end - a_start));
        if (yes) {
            title_end_idx = k - 1;
            author_idx = k;
            author_ok = 1;
            break;
        }
    }

    if (!author_ok) {

        return 0;
    }

    const char* title_end = seps[title_end_idx];
    const char* author_start = seps[author_idx - 1] + 3;
    const char* author_end = seps[author_idx];

    /* title: заменяем, если текущий пустой или однословный, а filename
       даёт многословный. */
    {
        char* t = pdf_trim_dup(basename, (size_t)(title_end - basename));
        if (t && t[0]) {
            int cur_short = !meta->title || !meta->title[0] || strchr(meta->title, ' ') == NULL;
            int new_multi = strchr(t, ' ') != NULL;
            if (cur_short && new_multi) {
                free(meta->title);
                meta->title = t;
            } else if (!meta->title || !meta->title[0]) {
                meta->title = t;
            } else {
                free(t);
            }
        } else {
            free(t);
        }
    }

    /* author */
    if (!meta->author) {
        char* a = pdf_trim_dup(author_start, (size_t)(author_end - author_start));
        if (a && a[0]) {
            trim_string(a);
            meta->author = a;
        } else {
            free(a);
        }
    }

    /* publisher/year */
    const char* pub_start = author_end + 3;
    if (!meta->year) {
        for (const char* q = pub_start; *q; q++) {
            if (isdigit((unsigned char)q[0]) && isdigit((unsigned char)q[1]) && isdigit((unsigned char)q[2]) && isdigit((unsigned char)q[3])) {
                int y = atoi(q);
                if (y >= 1800 && y <= 2100) {
                    meta->year = y;
                    break;
                }
            }
        }
    }
    if (!meta->publisher) {
        const char* paren = strchr(pub_start, '(');
        if (paren && paren > pub_start) {
            char* pub = pdf_trim_dup(pub_start, (size_t)(paren - pub_start));
            if (pub) {
                size_t l = strlen(pub);
                while (l > 0 && (pub[l - 1] == ',' || pub[l - 1] == ' '))
                    pub[--l] = '\0';
                if (l > 0)
                    meta->publisher = pub;
                else
                    free(pub);
            }
        }
    }

    return 1;
}

int pdf_looks_like_author(const char* s, size_t len)
{
    if (!s || len == 0) {
        fprintf(stderr, "[LAA] -> 0 (empty)\n");
        return 0;
    }
    if (len > 200) {
        return 0;
    }
    if (memmem(s, len, "Коллектив", 9)) {
        return 1;
    }
    size_t i = 0;
    while (i < len) {
        unsigned int cp;
        int dl = pdf_utf8_decode(s + i, len - i, &cp);
        if (dl <= 0)
            break;
        size_t next = i + (size_t)dl;
        if (pdf_is_upper_cp(cp) && next < len && s[next] == '.') {
            size_t start = i;
            int at_start = (start == 0);
            int after_space = 0;
            if (!at_start) {
                size_t back = 1;
                while (back < 4 && start >= back && ((unsigned char)s[start - back] & 0xC0) == 0x80)
                    back++;
                if (start >= back && (unsigned char)s[start - back] == ' ')
                    after_space = 1;
            }

            if (at_start || after_space) {
                return 1;
            }
        }
        i = next;
    }
    return 0;
}
