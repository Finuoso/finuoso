<div class="col dashboard-widget" data-widget-id="{{ $widget->id }}"
     @if ($type->isConfigurable()) data-widget-type="{{ $widget->type }}" data-widget-subject="{{ $widget->setting($type->configField()) }}" @endif>
    <div class="card h-100">
        <div class="card-header fw-bold d-flex justify-content-between align-items-center gap-2">
            <span>{{ $type->title($widget) }}</span>
            <span class="d-flex align-items-center gap-2">
                @if ($type->isConfigurable())
                    <button type="button" class="btn btn-link btn-sm p-0 widget-configure widget-edit-only">Change</button>
                @endif
                <button type="button" class="btn-close widget-remove" aria-label="Remove widget"></button>
            </span>
        </div>
        @include($type->view(), ['data' => $data, 'widget' => $widget])
    </div>
</div>
