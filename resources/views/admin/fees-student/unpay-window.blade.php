@can($access.'-action')
{{-- One window for every row: the payments of the chosen fee are fetched when it opens, so they are never out of date. --}}
<div class="modal fade" id="unpayModal" tabindex="-1" role="dialog" aria-labelledby="unpayTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document"><div class="modal-content"></div></div>
</div>
@push('scripts')
<script>
(function () {
    var modal = document.getElementById('unpayModal'), box = modal.querySelector('.modal-content');
    var failed = @json(__('The payments could not be loaded. Check the connection and try again.'));
    $(document).on('click', '[data-unpay]', function () {
        var url = this.getAttribute('data-unpay');
        box.innerHTML = '<div class="modal-body text-center p-4" id="unpayTitle">' + @json(__('Loading…')) + '</div>';
        $(modal).modal('show');
        $.get(url).done(function (html) { box.innerHTML = html; check(); }).fail(function (xhr) {
            box.querySelector('.modal-body').textContent = xhr.status === 403 ? @json(__('You are not allowed to do this.')) : failed;
        });
    });
    // At least one payment must be ticked before the review opens.
    function check() {
        var boxes = [].slice.call(modal.querySelectorAll('[name="payments[]"]'));
        if (boxes.length) { boxes[0].setCustomValidity(boxes.some(function (b) { return b.checked; }) ? '' : @json(__('Tick the payment that was wrong.'))); }
    }
    modal.addEventListener('change', check);
})();
</script>
@endpush
@endcan
