<?php

namespace StatamicRadPack\Typesense\Typesense;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Statamic\Contracts\Search\Searchable;
use Statamic\Facades\Blink;
use Statamic\Search\Documents;
use Statamic\Search\Index as BaseIndex;
use Statamic\Search\Result;
use Statamic\Support\Arr;
use StatamicRadPack\Typesense\Exceptions\ImportFailedException;
use Typesense\Client;
use Typesense\Collection as TypesenseCollection;
use Typesense\Exceptions\ObjectNotFound;
use Typesense\Exceptions\TypesenseClientError;

class Index extends BaseIndex
{
    protected $client;

    public function __construct(Client $client, $name, array $config, ?string $locale = null)
    {
        $this->client = $client;

        parent::__construct($name, $config, $locale);
    }

    public function search($query)
    {
        return (new Query($this))->query($query);
    }

    public function insert($document)
    {
        return $this->insertMultiple(collect([$document]));
    }

    public function fields(Searchable $searchable)
    {
        return array_merge(
            $this->searchables()->fields($searchable),
            $this->getDefaultFields($searchable)
        );
    }

    public function delete($document)
    {
        try {
            $this->collection()->documents[$document->getSearchReference()]?->delete();
        } catch (ObjectNotFound $e) {
            // Nothing to do when the document, or the whole collection, isn't there.
        }
    }

    public function exists()
    {
        return (bool) $this->collection()->exists();
    }

    public function insertDocuments(Documents $documents)
    {
        $results = $this->getOrCreateIndex()->documents->import($documents->all(), ['action' => 'upsert', 'return_id' => true]);

        $failures = collect($results)->filter(fn ($result) => ! ($result['success'] ?? false))->values();

        if ($failures->isEmpty()) {
            return;
        }

        if (Arr::get($this->config, 'throw_on_import_failure', false)) {
            throw new ImportFailedException($this->name, $failures->all());
        }

        Log::warning(sprintf('Typesense rejected %d document(s) during import into the [%s] index.', $failures->count(), $this->name), [
            'failures' => $failures
                ->take(10)
                ->map(fn ($failure) => [
                    'id' => $failure['id'] ?? null,
                    'error' => $failure['error'] ?? null,
                ])
                ->all(),
        ]);
    }

    protected function deleteIndex()
    {
        if (! ($collection = $this->collection())->exists()) {
            return;
        }

        $collection->delete();

        // The client caches this Collection instance, and deleting through it doesn't
        // clear its exists flag. Without this, update() would delete the collection and
        // then skip recreating it, leaving every subsequent import with nowhere to go.
        $collection->setExists(false);
    }

    public function update()
    {
        $this->deleteIndex();

        $this->getOrCreateIndex();

        $this->searchables()->lazy()->each(fn ($searchables) => $this->insertMultiple($searchables));

        return $this;
    }

    public function searchUsingApi($query, array $options = []): array
    {
        $options['q'] = $query ?? '';

        $options = array_merge(Arr::get($this->config, 'settings.search_options', []), $options);

        if (! array_key_exists('query_by', $options)) {
            $schema = Arr::get($this->config, 'settings.schema', []);

            // if we have fields in our schema use any strings, otherwise *
            $options['query_by'] = collect($schema['fields'] ?? [])
                ->filter(fn ($field) => $field['type'] == 'string')
                ->map(fn ($field) => $field['name'])
                ->values()
                ->join(',') ?: '*';
        }

        if (! $this->exists()) {
            return ['raw' => [], 'results' => collect()];
        }

        // Using POST multiSearch to avoid potential request size limitations
        // (regular search uses GET and is limited in size by Typesense)
        $searchRequest = [
            'searches' => [
                array_merge($options, [
                    'collection' => $this->name,
                ]),
            ],
        ];

        $searchResults = $this->client->multiSearch->perform($searchRequest, []);
        $searchResults = array_shift($searchResults['results']);

        // Typesense answers with a 200 even when an individual search failed, so the error
        // only shows up in the result itself.
        if (! is_null($error = Arr::get($searchResults, 'error'))) {
            throw new TypesenseClientError($error, (int) Arr::get($searchResults, 'code', 0));
        }

        $total = count($searchResults['hits']);

        return [
            'raw' => $searchResults,
            'results' => collect($searchResults['hits'] ?? [])
                ->map(function ($result, $i) use ($total) {
                    $result['document']['reference'] = $result['document']['id'];
                    $result['document']['search_score'] = Arr::get($this->config, 'settings.maintain_ranking', false) ? ($total - $i) : (int) ($result['text_match'] ?? 0);
                    $result['document']['search_highlight'] = $result['highlight'] ?? [];

                    return $result['document'];
                }),
        ];
    }

    public function getOrCreateIndex()
    {
        $collection = $this->collection();

        // The client hands back the same Collection instance for a given name and
        // remembers whether it exists, so this only asks Typesense the first time.
        // Calling retrieve() directly would repeat that request on every insert,
        // delete, count and search.
        if ($collection->exists()) {
            return $collection;
        }

        $schema = Arr::get($this->config, 'settings.schema', []);
        $schema['name'] = $this->name;

        if (! isset($schema['fields'])) {
            $schema['fields'] = [
                ['name' => '.*', 'type' => 'auto'],
            ];
        }

        $this->client->getCollections()->create($schema);

        $collection->setExists(true);

        return $collection;
    }

    public function getTypesenseSchemaFields(): Collection
    {
        return Blink::once('statamic-typesense::schema::'.$this->name(), function () {
            return $this->exists() ? collect(Arr::get($this->collection()->retrieve(), 'fields', [])) : collect();
        });
    }

    private function collection(): TypesenseCollection
    {
        return $this->client->getCollections()->{$this->name};
    }

    private function getDefaultFields(Searchable $entry): array
    {
        return [
            'id' => $entry->getSearchReference(),
        ];
    }

    public function getCount()
    {
        return $this->exists() ? ($this->collection()->retrieve()['num_documents'] ?? 0) : 0;
    }

    public function client()
    {
        return $this->client;
    }

    public function extraAugmentedResultData(Result $result)
    {

        if (is_null($highlight = Arr::get($result->getRawResult(), 'search_highlight')) && ! empty($highlight)) {
            return [];
        }

        return ['search_highlight' => Arr::get(Arr::first($highlight), 'snippet')];
    }
}
