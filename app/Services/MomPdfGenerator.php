<?php

namespace App\Services;

use App\Models\Meeting;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\Storage;
use League\CommonMark\CommonMarkConverter;
use League\CommonMark\Extension\Autolink\AutolinkExtension;
use League\CommonMark\Extension\Strikethrough\StrikethroughExtension;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\Extension\TaskList\TaskListExtension;

class MomPdfGenerator
{
    /**
     * Render markdown MoM menjadi PDF dan simpan ke storage.
     *
     * @return string path relatif storage, mis. pdfs/mom-1.pdf
     */
    public function generate(Meeting $meeting): string
    {
        $document = view('pdf.mom', [
            'title' => (string) $meeting->title,
            'html' => $this->markdownToHtml((string) $meeting->markdown),
        ])->render();

        // isRemoteEnabled false: PDF harus mandiri, tanpa fetch resource dari jaringan.
        $options = new Options;
        $options->set('isRemoteEnabled', false);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($document);
        $dompdf->render();

        $path = "pdfs/mom-{$meeting->id}.pdf";

        // Disk eksplisit: PDF harus berada di storage privat yang sama dengan
        // audio dan chunk, apa pun nilai FILESYSTEM_DISK di environment.
        Storage::disk('local')->put($path, $dompdf->output());

        return $path;
    }

    private function markdownToHtml(string $markdown): string
    {
        $converter = new CommonMarkConverter([
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]);

        $converter->getEnvironment()
            ->addExtension(new TableExtension)
            ->addExtension(new AutolinkExtension)
            ->addExtension(new StrikethroughExtension)
            ->addExtension(new TaskListExtension);

        return (string) $converter->convert($markdown);
    }
}
