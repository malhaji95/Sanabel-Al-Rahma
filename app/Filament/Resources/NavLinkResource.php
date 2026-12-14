<?php

namespace App\Filament\Resources;

use App\Filament\Resources\NavLinkResource\Pages;
use App\Models\ContentCard;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

/**
 * T-430 — «نحتاج أن تكون القائمة الرئيسية ديناميكية وقابلة للإدارة من لوحة
 * التحكم», 13 December.
 *
 * The bar's rows have been `content_cards` with block `nav_link` since T-89;
 * this is their own screen, so a heading is added, hidden, renamed, moved or
 * pointed somewhere else without a release. Deleting is soft (rule 3), and a
 * deleted row is restored from the same list.
 *
 * The order is the numeric «الترتيب» and not drag-and-drop: Filament's
 * reorder writes one bulk update that the audit trail never sees.
 */
class NavLinkResource extends Resource
{
    protected static ?string $model = ContentCard::class;

    protected static ?string $navigationIcon = 'heroicon-o-bars-3';

    protected static ?string $slug = 'nav-links';

    public static function getNavigationGroup(): ?string
    {
        return __('sanabel.nav.content');
    }

    public static function getModelLabel(): string
    {
        return __('sanabel.nav_link.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('sanabel.nav_link.plural');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('block', 'nav_link')
            ->withoutGlobalScopes([SoftDeletingScope::class]);
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('title_ar')
                ->label(__('sanabel.nav_link.title'))
                ->required()
                ->maxLength(255),

            Forms\Components\TextInput::make('link')
                ->label(__('sanabel.nav_link.link'))
                ->helperText(__('sanabel.nav_link.link_help'))
                ->maxLength(255)
                // A heading on the bar that leads nowhere is not drawn, so a
                // row switched on is asked for its link here and not silently
                // missing from the site.
                ->required(fn (Forms\Get $get) => (bool) $get('is_published'))
                // T-447 — a path inside the site or a web address, nothing
                // else: the value is drawn into an href on every page, and a
                // `javascript:` link there would run in every reader's browser.
                // A link starting `//` is another host's, not a path here,
                // and a browser reads `/\` or `/` followed by a tab the same way.
                ->rule('regex:/^(\/(?![\/\\\\\s])|https?:\/\/)/i')
                ->validationMessages(['regex' => __('sanabel.nav_link.link_invalid')]),

            Forms\Components\Toggle::make('is_published')
                ->label(__('sanabel.nav_link.is_published'))
                ->default(true)
                ->live(),

            Forms\Components\Toggle::make('is_highlighted')
                ->label(__('sanabel.nav_link.is_highlighted'))
                ->helperText(__('sanabel.nav_link.is_highlighted_help'))
                ->default(false),

            Forms\Components\Select::make('feature_flag')
                ->label(__('sanabel.nav_link.feature_flag'))
                ->helperText(__('sanabel.nav_link.feature_flag_help'))
                ->options(self::doors())
                ->nullable(),

            Forms\Components\TextInput::make('sort_order')
                ->label(__('sanabel.nav_link.sort_order'))
                ->numeric()
                ->minValue(0)
                ->default(0),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('sort_order')->label(__('sanabel.nav_link.sort_order'))->numeric()->sortable(),
                Tables\Columns\TextColumn::make('title_ar')->label(__('sanabel.nav_link.title'))->searchable(),
                Tables\Columns\TextColumn::make('link')->label(__('sanabel.nav_link.link')),
                Tables\Columns\IconColumn::make('is_published')->label(__('sanabel.nav_link.is_published'))->boolean(),
                Tables\Columns\IconColumn::make('is_highlighted')->label(__('sanabel.nav_link.is_highlighted'))->boolean(),
                Tables\Columns\TextColumn::make('feature_flag')
                    ->label(__('sanabel.nav_link.feature_flag'))
                    ->formatStateUsing(fn (?string $state) => $state ? (self::doors()[$state] ?? $state) : null),
            ])
            ->filters([
                Tables\Filters\TrashedFilter::make(),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
                Tables\Actions\RestoreAction::make(),
            ])
            ->defaultSort('sort_order')
            ->paginated([25, 50, 100]);
    }

    /** The platform's doors, as the screen that opens and closes them names them. */
    private static function doors(): array
    {
        return collect(array_keys((array) config('sanabel.features', [])))
            ->mapWithKeys(fn (string $key) => [$key => __('sanabel.features.'.$key)])
            ->all();
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListNavLinks::route('/'),
            'create' => Pages\CreateNavLink::route('/create'),
            'edit' => Pages\EditNavLink::route('/{record}/edit'),
        ];
    }
}
