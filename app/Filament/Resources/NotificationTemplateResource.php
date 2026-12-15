<?php

namespace App\Filament\Resources;

use App\Filament\Resources\NotificationTemplateResource\Pages;
use App\Models\NotificationTemplate;
use App\Services\Notifications\WhatsAppSender;
use Closure;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * T-480 — «قوالب الإشعارات»: every notification the system sends, its text,
 * whether it is sent, and on which channels.
 *
 * A text may carry only the placeholders its default carries, plus the link,
 * and must keep the ones its default carries: an edited text can say less
 * about a file than the default, never more (rule 10).
 */
class NotificationTemplateResource extends Resource
{
    protected static ?string $model = NotificationTemplate::class;

    protected static ?string $navigationIcon = 'heroicon-o-bell-alert';

    public static function getNavigationGroup(): ?string
    {
        return __('sanabel.nav.system');
    }

    public static function getModelLabel(): string
    {
        return __('sanabel.notification_templates.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('sanabel.notification_templates.plural');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    /** @return array<string, string> */
    public static function channelOptions(): array
    {
        return collect(NotificationTemplate::CHANNELS)
            ->mapWithKeys(fn (string $channel) => [$channel => __('sanabel.notification_delivery.channels.'.$channel)
                .($channel === 'whatsapp' && ! WhatsAppSender::connected() ? ' ('.__('sanabel.notification_templates.not_connected').')' : '')])
            ->all();
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Toggle::make('enabled')
                ->label(__('sanabel.notification_templates.enabled'))
                ->helperText(fn (?NotificationTemplate $record) => $record?->mandatory()
                    ? __('sanabel.notification_templates.mandatory_help')
                    : __('sanabel.notification_templates.enabled_help'))
                ->disabled(fn (?NotificationTemplate $record) => (bool) $record?->mandatory()),

            Forms\Components\CheckboxList::make('channels')
                ->label(__('sanabel.notification_templates.channels'))
                ->helperText(fn (?NotificationTemplate $record) => __(match (true) {
                    (bool) $record?->byGiver() => 'sanabel.notification_templates.by_giver_help',
                    // T-480 — the giver with no account is reached by SMS whatever the box says.
                    $record?->key === 'gift_card_ready' => 'sanabel.notification_templates.gift_card_ready_help',
                    default => 'sanabel.notification_templates.channels_help',
                }))
                ->options(fn () => self::channelOptions())
                ->disableOptionWhen(fn (string $value, ?NotificationTemplate $record) => match (true) {
                    $value === 'whatsapp' && ! WhatsAppSender::connected() => true,
                    $value === 'in_app' && (bool) $record?->mandatory() => true,
                    (bool) $record?->byGiver() => $value !== 'sms',
                    default => false,
                })
                ->live()
                ->columns(4)
                ->rules([fn (?NotificationTemplate $record): Closure => function (string $attribute, $value, Closure $fail) use ($record) {
                    $chosen = array_values(array_intersect((array) $value, NotificationTemplate::CHANNELS));

                    if ($record?->mandatory() && ! in_array('in_app', $chosen, true)) {
                        $fail(__('sanabel.notification_templates.mandatory_cannot_stop'));
                    }

                    if ($chosen === []) {
                        $fail(__('sanabel.notification_templates.channel_required'));
                    }

                    // A disabled box is still a value a request can carry.
                    if (in_array('whatsapp', $chosen, true) && ! WhatsAppSender::connected()) {
                        $fail(__('sanabel.notification_templates.whatsapp_not_connected'));
                    }
                }]),

            Forms\Components\TextInput::make('subject')
                ->label(__('sanabel.notification_templates.subject'))
                ->helperText(__('sanabel.notification_templates.no_placeholders'))
                ->required()
                ->maxLength(255)
                ->rules([fn (): Closure => function (string $attribute, $value, Closure $fail) {
                    $found = NotificationTemplate::placeholdersIn((string) $value);

                    if ($found !== []) {
                        $fail(__('sanabel.notification_templates.unknown_placeholder', ['list' => self::listed($found)]));
                    }
                }]),

            Forms\Components\Textarea::make('body')
                ->label(__('sanabel.notification_templates.body'))
                ->required()
                ->rows(4)
                ->maxLength(1000)
                ->live(onBlur: true)
                ->helperText(fn (?NotificationTemplate $record, Get $get) => $record ? self::bodyHelp($record, (string) $get('body'), (array) $get('channels')) : null)
                ->rules([fn (?NotificationTemplate $record, Get $get): Closure => function (string $attribute, $value, Closure $fail) use ($record, $get) {
                    if (! $record) {
                        return;
                    }

                    $found = NotificationTemplate::placeholdersIn((string) $value);
                    $unknown = array_diff($found, $record->allowedPlaceholders());
                    $missing = array_diff($record->requiredPlaceholders(), $found);

                    if ($unknown !== []) {
                        $fail(__('sanabel.notification_templates.unknown_placeholder', ['list' => self::listed($unknown)]));
                    }

                    if ($missing !== []) {
                        $fail(__('sanabel.notification_templates.missing_placeholder', ['list' => self::listed($missing)]));
                    }

                    if (in_array('sms', (array) $get('channels'), true)) {
                        $length = $record->smsEstimate((string) $value);
                        $limit = $record->smsLimit((string) $value);

                        if ($length > $limit) {
                            $fail(__('sanabel.notification_templates.sms_too_long', ['length' => $length, 'limit' => $limit]));
                        }
                    }
                }]),
        ])->columns(1);
    }

    private static function bodyHelp(NotificationTemplate $record, string $body, array $channels): string
    {
        $required = $record->requiredPlaceholders();

        $help = $required === []
            ? __('sanabel.notification_templates.placeholders_none_required', ['list' => self::listed($record->allowedPlaceholders())])
            : __('sanabel.notification_templates.placeholders', [
                'list' => self::listed($record->allowedPlaceholders()),
                'required' => self::listed($required),
            ]);

        if (in_array('sms', $channels, true)) {
            $help .= ' '.__('sanabel.notification_templates.sms_estimate', [
                'length' => $record->smsEstimate($body),
                'limit' => $record->smsLimit($body),
            ]);
        }

        return $help;
    }

    /** @param  array<int, string>  $placeholders */
    private static function listed(array $placeholders): string
    {
        // U+2068/U+2069 keep each «:name» reading left to right inside the Arabic line.
        return implode('، ', array_map(fn (string $name) => "\u{2068}:".$name."\u{2069}", $placeholders));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('key')
                    ->label(__('sanabel.notification_templates.template'))
                    ->formatStateUsing(fn (NotificationTemplate $record) => $record->subjectText())
                    ->description(fn (NotificationTemplate $record) => $record->key)
                    ->searchable(),
                Tables\Columns\TextColumn::make('recipient')
                    ->label(__('sanabel.notification_templates.recipient'))
                    ->state(fn (NotificationTemplate $record) => __('sanabel.notification_templates.recipients.'.$record->key))
                    ->wrap(),
                Tables\Columns\IconColumn::make('enabled')
                    ->label(__('sanabel.notification_templates.enabled'))
                    ->state(fn (NotificationTemplate $record) => $record->sends())
                    ->boolean(),
                Tables\Columns\TextColumn::make('mandatory')
                    ->label(__('sanabel.notification_templates.mandatory'))
                    ->state(fn (NotificationTemplate $record) => $record->mandatory() ? __('sanabel.notification_templates.mandatory') : null)
                    ->badge()
                    ->color('danger'),
                Tables\Columns\TextColumn::make('channels')
                    ->label(__('sanabel.notification_templates.channels'))
                    ->badge()
                    ->formatStateUsing(fn (string $state) => __('sanabel.notification_delivery.channels.'.$state)),
                Tables\Columns\IconColumn::make('edited')
                    ->label(__('sanabel.notification_templates.edited'))
                    ->state(fn (NotificationTemplate $record) => filled($record->subject) || filled($record->body))
                    ->boolean(),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                self::restoreAction(Tables\Actions\Action::class),
            ])
            ->defaultSort('id')
            ->paginated([50, 100]);
    }

    /**
     * «استعادة النص الافتراضي» — the subject and body go back to the
     * defaults; the switch and the channels stay as they are.
     *
     * @param  class-string<Tables\Actions\Action>|class-string<Action>  $class
     */
    public static function restoreAction(string $class): Tables\Actions\Action|Action
    {
        return $class::make('restoreDefault')
            ->label(__('sanabel.notification_templates.restore'))
            ->icon('heroicon-o-arrow-uturn-right')
            ->color('gray')
            ->requiresConfirmation()
            ->modalDescription(__('sanabel.notification_templates.restore_confirm'))
            ->visible(fn (NotificationTemplate $record) => (filled($record->subject) || filled($record->body))
                && (auth()->user()?->can('update', $record) ?? false))
            ->action(function (NotificationTemplate $record) {
                abort_unless(auth()->user()?->can('update', $record), 403);

                $record->update(['subject' => null, 'body' => null]);

                Notification::make()->title(__('sanabel.notification_templates.restored'))->success()->send();
            });
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListNotificationTemplates::route('/'),
            'edit' => Pages\EditNotificationTemplate::route('/{record}/edit'),
        ];
    }
}
