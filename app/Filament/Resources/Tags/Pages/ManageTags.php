<?php

declare(strict_types=1);

namespace App\Filament\Resources\Tags\Pages;

use App\Filament\Concerns\HasPageHelp;
use App\Filament\Resources\Tags\TagResource;
use App\Models\Tag;
use App\Services\Tags\Tags;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Filament\Tables\Table;

class ManageTags extends ManageRecords
{
    use HasPageHelp;

    protected static string $resource = TagResource::class;

    public static function helpPageId(): string
    {
        return 'list_tags';
    }

    public function table(Table $table): Table
    {
        return parent::table($table)->emptyStateActions([$this->createTagAction()]);
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->createTagAction(),
        ];
    }

    /** HN-12: the first action of the list, offered in the header and on the empty table. */
    private function createTagAction(): CreateAction
    {
        return CreateAction::make()
            ->modalHeading(__('automation.tags.create_title'))
            ->createAnother(false)
            ->using(fn (array $data): Tag => app(Tags::class)->create(TagResource::actor(), $data));
    }
}
