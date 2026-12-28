{{-- AR-1 §3.3 recovery kit notice (normal admin, Super Administrators only). --}}
<div role="status" class="fi-section rounded-xl p-4 mb-4" style="border:1px solid #d97706;background:#fffbeb;color:#78350f">
    {{ $notice }} <a href="{{ url(trim((string) config('cms.admin_path', 'admin'), '/').'/recovery-kit') }}" style="text-decoration:underline">{{ tn_trans('Manage recovery kit') }}</a>
</div>
