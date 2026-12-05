<?php

namespace App\Filament\Resources;

use App\Filament\Resources\MediaKitItemResource\Pages;
use App\Models\MediaKitItem;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * T-373 — «المكتبة الاعلامية», where the association writes the post once.
 *
 * Every ambassador then shares the same words. The alternative is each of
 * them writing their own about a family they have never met, and the
 * association learning what was said after it was said.
 *
 * Nothing on this screen is a household's: it is the association's own
 * artwork and its own sentences. A file number may be typed into one by
 * hand, which is the association publishing its own file number, exactly as
 * a campaign's title may name it.
 */
class MediaKitItemResource extends Resource
{
    protected static ?string $model = MediaKitItem::class;

    protected static ?string $navigationIcon = 'heroicon-o-photo';

    protected static ?int $navigationSort = 46;

    public static function getNavigationGroup(): ?string
    {
        return __('sanabel.nav.money');
    }

    public static function getModelLabel(): string
    {
        return __('sanabel.media_kit.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('sanabel.media_kit.plural');
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('title_ar')
                ->label(__('sanabel.media_kit.title_ar'))
                ->required()
                ->maxLength(191)
                ->columnSpanFull(),

            /*
             | The words an ambassador copies, kept as they were typed. The
             | line breaks the association puts in a post are part of the
             | post.
             */
            Forms\Components\Textarea::make('body_ar')
                ->label(__('sanabel.media_kit.body_ar'))
                ->helperText(__('sanabel.media_kit.body_help'))
                ->rows(6)
                ->columnSpanFull(),

            // The same upload a campaign's artwork uses: public, because an
            // ambassador has to save it and send it on.
            Forms\Components\FileUpload::make('image')
                ->label(__('sanabel.media_kit.image'))
                ->helperText(__('sanabel.media_kit.image_help'))
                ->image()
                ->acceptedFileTypes(config('sanabel.media.artwork_types'))
                ->disk('public')
                ->directory('media-kit')
                ->maxSize(4096)
                ->columnSpanFull(),

            Forms\Components\TextInput::make('link')
                ->label(__('sanabel.media_kit.link'))
                ->helperText(__('sanabel.media_kit.link_help'))
                ->url()
                ->maxLength(2048)
                ->columnSpanFull(),

            Forms\Components\TextInput::make('sort_order')
                ->label(__('sanabel.media_kit.sort_order'))
                ->helperText(__('sanabel.media_kit.sort_help'))
                ->numeric()
                ->default(0),

            /*
             | Off by default. A post reaches every ambassador the moment this
             | is on, so it is turned on deliberately and never by forgetting.
             */
            Forms\Components\Toggle::make('is_published')
                ->label(__('sanabel.media_kit.is_published'))
                ->helperText(__('sanabel.media_kit.is_published_help')),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->columns([
                Tables\Columns\ImageColumn::make('image')
                    ->label(__('sanabel.media_kit.image'))
                    ->disk('public'),

                Tables\Columns\TextColumn::make('title_ar')
                    ->label(__('sanabel.media_kit.title_ar'))
                    ->searchable()
                    ->wrap(),

                Tables\Columns\IconColumn::make('is_published')
                    ->label(__('sanabel.media_kit.is_published'))
                    ->boolean(),

                Tables\Columns\TextColumn::make('sort_order')
                    ->label(__('sanabel.media_kit.sort_order'))
                    ->sortable(),

                Tables\Columns\TextColumn::make('updated_at')
                    ->label(__('sanabel.media_kit.updated_at'))
                    ->dateTime('Y-m-d')
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\TernaryFilter::make('is_published')
                    ->label(__('sanabel.media_kit.is_published')),
            ])
            ->actions([
                Tables\Actions\EditAction::make()
                    ->visible(fn (MediaKitItem $record) => auth()->user()->can('update', $record)),
            ])
            ->emptyStateHeading(__('sanabel.media_kit.none'))
            ->emptyStateDescription(__('sanabel.media_kit.none_help'));
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListMediaKitItems::route('/'),
            'create' => Pages\CreateMediaKitItem::route('/create'),
            'edit' => Pages\EditMediaKitItem::route('/{record}/edit'),
        ];
    }
}
