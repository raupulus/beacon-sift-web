<?php

namespace App\Console\Commands;

use App\Models\NewsItem;
use Illuminate\Console\Command;

/**
 * Detecta y limpia entradas duplicadas en news_items generadas cuando una fuente
 * edita el slug/URL o el GUID tras publicar, conservando la versión más reciente.
 */
class DeduplicateNewsItemsCommand extends Command
{
    protected $signature = 'beacon:deduplicate
        {--dry-run : Muestra los duplicados detectados sin eliminar ningún registro}';

    protected $description = 'Elimina noticias duplicadas por fuente, fecha exacta/URL y titular normalizado conservando la más reciente';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        /** @var array<int, array{kept_id: int, title: string, url: string}> $duplicatesToDelete */
        $duplicatesToDelete = [];

        // 1. Duplicados con misma fuente + misma fecha exacta de publicación + mismo titular normalizado
        $timestampGroups = NewsItem::query()
            ->select('source_id', 'published_at')
            ->groupBy('source_id', 'published_at')
            ->havingRaw('count(*) > 1')
            ->get();

        foreach ($timestampGroups as $group) {
            $candidates = NewsItem::query()
                ->where('source_id', $group->source_id)
                ->where('published_at', $group->getRawOriginal('published_at'))
                ->orderByDesc('id')
                ->get(['id', 'title', 'url']);

            $this->collectDuplicates($candidates, $duplicatesToDelete);
        }

        // 2. Duplicados con misma fuente + misma URL exacta + mismo titular normalizado
        $urlGroups = NewsItem::query()
            ->select('source_id', 'url')
            ->groupBy('source_id', 'url')
            ->havingRaw('count(*) > 1')
            ->get();

        foreach ($urlGroups as $group) {
            $candidates = NewsItem::query()
                ->where('source_id', $group->source_id)
                ->where('url', $group->url)
                ->orderByDesc('id')
                ->get(['id', 'title', 'url']);

            $this->collectDuplicates($candidates, $duplicatesToDelete);
        }

        if ($duplicatesToDelete === []) {
            $this->info('No se han encontrado entradas duplicadas.');

            return self::SUCCESS;
        }

        foreach ($duplicatesToDelete as $duplicateId => $meta) {
            $this->line(sprintf(
                '[%s] #%d (conservando #%d) — %s',
                $dryRun ? 'DRY-RUN' : 'ELIMINAR',
                $duplicateId,
                $meta['kept_id'],
                $meta['title'],
            ));
        }

        if ($dryRun) {
            $this->info(sprintf(
                'Simulación completada: %d entrada(s) duplicada(s) detectada(s). Ejecuta sin --dry-run para eliminarlas.',
                count($duplicatesToDelete),
            ));

            return self::SUCCESS;
        }

        $deleted = 0;
        foreach (array_chunk(array_keys($duplicatesToDelete), 500) as $chunk) {
            $deleted += NewsItem::query()->whereIn('id', $chunk)->delete();
        }

        $this->info(sprintf('Deduplicación completada: %d entrada(s) duplicada(s) eliminada(s).', $deleted));

        return self::SUCCESS;
    }

    /**
     * @param  iterable<int, NewsItem>  $candidates
     * @param  array<int, array{kept_id: int, title: string, url: string}>  $duplicatesToDelete
     */
    private function collectDuplicates(iterable $candidates, array &$duplicatesToDelete): void
    {
        /** @var array<string, list<NewsItem>> $byNormalizedTitle */
        $byNormalizedTitle = [];

        foreach ($candidates as $item) {
            if (isset($duplicatesToDelete[$item->id])) {
                continue;
            }

            $key = NewsItem::normalizeTitle($item->title);
            $byNormalizedTitle[$key][] = $item;
        }

        foreach ($byNormalizedTitle as $bucket) {
            if (count($bucket) < 2) {
                continue;
            }

            // Los candidatos llegan ordenados por id DESC: conservamos el más reciente (URL/fingerprint actualizados)
            $kept = $bucket[0];

            foreach (array_slice($bucket, 1) as $duplicate) {
                $duplicatesToDelete[$duplicate->id] = [
                    'kept_id' => $kept->id,
                    'title' => $duplicate->title,
                    'url' => $duplicate->url,
                ];
            }
        }
    }
}
