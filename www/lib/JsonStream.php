<?php

// lib/JsonStream.php

final class JsonStream
{
    /** @var resource */
    private $out;

    /** @var array<int, bool> стек: true — контейнер пуст, false — уже есть элементы */
    private array $firstStack = [];

    public function __construct(string $wrapper = 'php://output')
    {
        while (ob_get_level() > 0) {
            @ob_end_flush();
        }
        $this->out = @fopen($wrapper, 'wb');
        if ($this->out === false) {
            throw new RuntimeException('JsonStream: cannot open ' . $wrapper);
        }
    }

    // ---------- контейнеры ----------

    public function openObject(?string $key = null): void
    {
        if ($key !== null) {
            $this->beforeValue();               // запятая в родителе, если надо
            $this->raw(json_encode($key, JSON_UNESCAPED_UNICODE) . ':');
        }
        $this->raw('{');
        $this->firstStack[] = true;             // новый контекст — пуст
    }

    public function closeObject(): void
    {
        $this->raw('}');
        array_pop($this->firstStack);
        // после закрытия — родитель уже "не пуст"
        if (!empty($this->firstStack)) {
            $this->firstStack[count($this->firstStack) - 1] = false;
        }
    }

    public function openArray(?string $key = null): void
    {
        if ($key !== null) {
            $this->beforeValue();
            $this->raw(json_encode($key, JSON_UNESCAPED_UNICODE) . ':');
        }
        $this->raw('[');
        $this->firstStack[] = true;
    }

    public function closeArray(): void
    {
        $this->raw(']');
        array_pop($this->firstStack);
        if (!empty($this->firstStack)) {
            $this->firstStack[count($this->firstStack) - 1] = false;
        }
    }

    // ---------- значения ----------

    /** Значение внутри текущего массива/объекта. */
    public function value($value): void
    {
        $this->beforeValue();
        $this->raw($this->encode($value));
    }

    /** key => value внутри текущего объекта. */
    public function keyValue(string $key, $value): void
    {
        $this->beforeValue();
        $this->raw(json_encode($key, JSON_UNESCAPED_UNICODE) . ':');
        $this->raw($this->encode($value));
    }

    /** Стрим коллекции: key => [ ... ] */
    public function streamCollection(string $key, iterable $items): int
    {
        $this->openArray($key);
        $n = 0;
        foreach ($items as $item) {
            $this->value($item);
            $n++;
            if (($n & 0xFF) === 0) {
                $this->flush();
            }
        }
        $this->closeArray();
        return $n;
    }

    public function flush(): void
    {
        @fflush($this->out);
    }

    // ---------- internals ----------

    /** Поставить запятую, если в текущем контейнере уже что-то было. */
    private function beforeValue(): void
    {
        if (empty($this->firstStack)) {
            // значение верхнего уровня — не наш случай, но на всякий случай
            return;
        }
        $idx = count($this->firstStack) - 1;
        if ($this->firstStack[$idx]) {
            $this->firstStack[$idx] = false;    // первый элемент — без запятой
        } else {
            $this->raw(',');                    // последующие — с запятой
        }
    }

    private function raw(string $s): void
    {
        if (@fwrite($this->out, $s) === false) {
            throw new RuntimeException('JsonStream: write failed');
        }
    }

    private function encode($value): string
    {
        $flags = JSON_UNESCAPED_UNICODE
               | JSON_UNESCAPED_SLASHES
               | JSON_INVALID_UTF8_SUBSTITUTE;
        $json = json_encode($value, $flags);
        if ($json === false) {
            return '"' . addcslashes((string) $value, "\\\"\n\r\t") . '"';
        }
        return $json;
    }

    public function __destruct()
    {
        if (is_resource($this->out)) {
            @fflush($this->out);
            @fclose($this->out);
        }
    }
}
