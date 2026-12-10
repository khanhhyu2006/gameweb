<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use SimpleXMLElement;
use ZipArchive;

class RoomQuestionImporter
{
    private const WORD_NAMESPACE = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    /**
     * @return array<int, array{question: string, answer: string}>
     */
    public function fromText(string $text): array
    {
        return $this->parseLines(preg_split('/\R/u', $text) ?: []);
    }

    /**
     * @return array<int, array{question: string, answer: string}>
     */
    public function fromDocx(UploadedFile $file): array
    {
        if (! class_exists(ZipArchive::class)) {
            throw ValidationException::withMessages(['questions_file' => 'Máy chủ chưa bật tiện ích đọc tệp Word.']);
        }

        $archive = new ZipArchive;

        if ($archive->open($file->getRealPath()) !== true) {
            throw ValidationException::withMessages(['questions_file' => 'Không thể đọc tệp Word này.']);
        }

        $documentStat = $archive->statName('word/document.xml');

        if ($documentStat === false || $documentStat['size'] > 5 * 1024 * 1024) {
            $archive->close();
            throw ValidationException::withMessages(['questions_file' => 'Tệp Word không hợp lệ hoặc có dung lượng nội dung quá lớn.']);
        }

        $documentXml = $archive->getFromName('word/document.xml');
        $archive->close();

        if ($documentXml === false) {
            throw ValidationException::withMessages(['questions_file' => 'Tệp không có nội dung Word hợp lệ.']);
        }

        $document = simplexml_load_string($documentXml, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);

        if (! $document instanceof SimpleXMLElement) {
            throw ValidationException::withMessages(['questions_file' => 'Không thể đọc nội dung trong tệp Word.']);
        }

        $document->registerXPathNamespace('w', self::WORD_NAMESPACE);
        $questions = [];
        $paragraphs = [];

        foreach ($document->xpath('/w:document/w:body/*') ?: [] as $element) {
            if ($element->getName() === 'tbl') {
                foreach ($element->xpath('./w:tr') ?: [] as $row) {
                    $cells = [];

                    foreach ($row->xpath('./w:tc') ?: [] as $cell) {
                        $cells[] = $this->elementText($cell);
                    }

                    if (count($cells) >= 2 && ! $this->isHeaderRow($cells)) {
                        $questions[] = ['question' => $cells[0], 'answer' => $cells[1]];
                    }

                    if (count($questions) > 20) {
                        $this->tooManyQuestions();
                    }
                }

                continue;
            }

            if ($element->getName() === 'p') {
                $paragraphs[] = $this->elementText($element);
            }
        }

        return $this->merge($questions, $this->parseLines($paragraphs));
    }

    /**
     * @param  array<int, array{question: string, answer: string}>  $first
     * @param  array<int, array{question: string, answer: string}>  $second
     * @return array<int, array{question: string, answer: string}>
     */
    public function merge(array $first, array $second): array
    {
        return $this->cleanQuestions([...$first, ...$second]);
    }

    /**
     * @param  array<int, string>  $lines
     * @return array<int, array{question: string, answer: string}>
     */
    private function parseLines(array $lines): array
    {
        $questions = [];
        $pendingQuestion = null;

        foreach ($lines as $line) {
            $line = trim($line);

            if ($line === '') {
                continue;
            }

            $parts = preg_split('/\s*(?:\||=>|\t)\s*/u', $line, 2);

            if (count($parts) === 2) {
                $questions[] = ['question' => $parts[0], 'answer' => $parts[1]];
                $pendingQuestion = null;
            } elseif (preg_match('/^(?:câu hỏi|question)\s*:\s*(.+)$/iu', $line, $matches) === 1) {
                $pendingQuestion = $matches[1];
            } elseif (preg_match('/^(?:đáp án|answer)\s*:\s*(.+)$/iu', $line, $matches) === 1 && $pendingQuestion !== null) {
                $questions[] = ['question' => $pendingQuestion, 'answer' => $matches[1]];
                $pendingQuestion = null;
            }

            if (count($questions) > 20) {
                $this->tooManyQuestions();
            }
        }

        return $this->cleanQuestions($questions);
    }

    private function elementText(SimpleXMLElement $element): string
    {
        $element->registerXPathNamespace('w', self::WORD_NAMESPACE);
        $parts = [];

        foreach ($element->xpath('.//w:t') ?: [] as $text) {
            $parts[] = (string) $text;
        }

        return trim(implode('', $parts));
    }

    /**
     * @param  array<int, string>  $cells
     */
    private function isHeaderRow(array $cells): bool
    {
        return preg_match('/^(?:câu hỏi|question)$/iu', trim($cells[0] ?? '')) === 1
            && preg_match('/^(?:đáp án|answer)$/iu', trim($cells[1] ?? '')) === 1;
    }

    /**
     * @param  array<int, array{question: string, answer: string}>  $questions
     * @return array<int, array{question: string, answer: string}>
     */
    private function cleanQuestions(array $questions): array
    {
        $clean = [];
        $seen = [];

        foreach ($questions as $question) {
            $prompt = trim(strip_tags((string) ($question['question'] ?? '')));
            $answer = trim(strip_tags((string) ($question['answer'] ?? '')));

            if ($prompt === '' && $answer === '') {
                continue;
            }

            if (mb_strlen($prompt) < 4 || mb_strlen($prompt) > 180 || mb_strlen($answer) < 1 || mb_strlen($answer) > 100) {
                throw ValidationException::withMessages([
                    'questions_text' => 'Mỗi câu hỏi cần dài 4–180 ký tự và đáp án cần dài 1–100 ký tự.',
                ]);
            }

            $key = mb_strtolower(preg_replace('/\s+/u', ' ', $prompt) ?? $prompt);

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $clean[] = ['question' => $prompt, 'answer' => $answer];

            if (count($clean) > 20) {
                $this->tooManyQuestions();
            }
        }

        return $clean;
    }

    private function tooManyQuestions(): never
    {
        throw ValidationException::withMessages(['questions_file' => 'Mỗi bộ câu hỏi nhận tối đa 20 câu.']);
    }
}
