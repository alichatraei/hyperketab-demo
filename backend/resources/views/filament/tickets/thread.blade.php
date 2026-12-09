{{-- «گفتگو» on the ticket page (both panels): the customer's messages on the right, staff replies on the left.
     Files open through short-lived signed URLs (App\Models\TicketMessage::attachmentUrl). --}}
@php
    use App\Filament\Support\Fa;

    /** @var \App\Models\Ticket $ticket */
    $ticket = $getRecord();
    $messages = $ticket->messages()->with('user:id,name')->get();
    $customerName = $ticket->customer?->name ?: 'مشتری';
    $size = fn (?int $bytes): string => $bytes === null ? '' : ($bytes >= 1048576
        ? Fa::megabytes($bytes)
        : Fa::digits((string) max(1, (int) round($bytes / 1024))).' KB');
@endphp

<x-dynamic-component :component="$getEntryWrapperView()" :entry="$entry">
    <style>
        .hk-thread { display: flex; flex-direction: column; gap: .85rem; }
        .hk-msg { max-width: min(85%, 36rem); border-radius: 1rem; padding: .7rem .95rem; line-height: 1.9; font-size: .9rem; }
        .hk-msg--customer { align-self: flex-start; background: var(--gray-100); color: var(--gray-950); border-start-start-radius: .3rem; }
        .hk-msg--staff { align-self: flex-end; background: color-mix(in oklab, var(--primary-500) 12%, transparent); color: var(--gray-950); border-start-end-radius: .3rem; }
        .dark .hk-msg--customer { background: var(--gray-800); color: var(--gray-50); }
        .dark .hk-msg--staff { background: color-mix(in oklab, var(--primary-500) 22%, transparent); color: var(--gray-50); }
        .hk-msg__head { display: flex; gap: .5rem; align-items: baseline; flex-wrap: wrap; font-size: .75rem; color: var(--gray-500); margin-bottom: .2rem; }
        .hk-msg__who { font-weight: 700; color: inherit; }
        .hk-msg--customer .hk-msg__who { color: var(--gray-700); }
        .hk-msg--staff .hk-msg__who { color: var(--primary-700); }
        .dark .hk-msg--customer .hk-msg__who { color: var(--gray-200); }
        .dark .hk-msg--staff .hk-msg__who { color: var(--primary-300); }
        .hk-msg__body { white-space: pre-wrap; overflow-wrap: anywhere; }
        .hk-msg__img { display: block; margin-top: .5rem; max-width: 16rem; max-height: 16rem; border-radius: .6rem; border: 1px solid var(--gray-200); object-fit: cover; }
        .hk-msg__file { display: inline-flex; align-items: center; gap: .4rem; margin-top: .5rem; padding: .35rem .7rem; border-radius: .6rem; background: var(--gray-50); border: 1px solid var(--gray-200); color: var(--gray-700); font-size: .8rem; text-decoration: none; }
        .dark .hk-msg__file { background: var(--gray-900); border-color: var(--gray-700); color: var(--gray-200); }
        .hk-msg__file:hover { text-decoration: underline; }
        .hk-msg__meta { font-size: .7rem; color: var(--gray-500); margin-top: .25rem; }
        .hk-thread__empty { color: var(--gray-500); font-size: .9rem; }
    </style>

    <div class="hk-thread" role="log" aria-label="پیام‌های تیکت">
        @forelse ($messages as $m)
            @php $staff = $m->isStaff(); @endphp
            <article @class(['hk-msg', 'hk-msg--staff' => $staff, 'hk-msg--customer' => ! $staff])>
                <div class="hk-msg__head">
                    <span class="hk-msg__who">{{ $staff ? 'پشتیبانی'.($m->user ? ' · '.$m->user->name : '') : $customerName }}</span>
                    <time datetime="{{ $m->created_at?->toIso8601String() }}">{{ Fa::dateTime($m->created_at) }}</time>
                </div>
                @if (filled($m->body))
                    <div class="hk-msg__body">{{ $m->body }}</div>
                @endif
                @if ($m->hasAttachment())
                    @php $url = $m->attachmentUrl(); @endphp
                    @if ($m->isImage())
                        <a href="{{ $url }}" target="_blank" rel="noopener" title="{{ $m->attachment_name }}">
                            <img class="hk-msg__img" src="{{ $url }}" alt="{{ $m->attachment_name }}" loading="lazy">
                        </a>
                    @else
                        <a class="hk-msg__file" href="{{ $url }}" target="_blank" rel="noopener">
                            <x-filament::icon icon="heroicon-o-document-text" class="h-4 w-4" />
                            <span>{{ $m->attachment_name }}</span>
                            <span dir="ltr">{{ $size($m->attachment_size) }}</span>
                        </a>
                    @endif
                @endif
                @if ($staff)
                    <div class="hk-msg__meta">
                        {{ $m->read_at ? 'مشتری دید · '.Fa::dateTime($m->read_at) : 'هنوز دیده نشده' }}
                        @if ($m->notify_status === 'none') · مشتری اعلان روشنی ندارد @elseif ($m->notify_status === 'failed') · اعلان نرسید @endif
                        @if ($m->sms_status === 'pending') · پیامک در صف @elseif ($m->sms_status === 'sent') · پیامک ارسال شد @elseif ($m->sms_status === 'failed') · پیامک ارسال نشد @endif
                    </div>
                @endif
            </article>
        @empty
            <p class="hk-thread__empty">پیامی ندارد.</p>
        @endforelse
    </div>
</x-dynamic-component>
