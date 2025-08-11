(function ($) {
    function validate() {
        var $input = $("input[name='uk_time_up_datetime']");
        if (!$input.length) return;
        var val = $input.val();
        var $msg = $("#uk-time-up-msg");
        if (!val) {
            $input.removeClass(UKTimeUpAdmin.warnClass);
            $msg.remove();
            return;
        }
        // 文字列を Date に
        var selected = new Date(val.replace('T', ' ') + ':00'); // 秒補完
        if (isNaN(selected.getTime())) {
            return; // フォーマット不正は無視
        }
        // 現在(ローカル)と比較: HTML datetime-local はローカルタイム扱い
        var now = new Date();
        if (selected.getTime() < now.getTime()) {
            $input.addClass(UKTimeUpAdmin.warnClass);
            if (!$msg.length) {
                $('<div/>', {
                    id: 'uk-time-up-msg',
                    class: 'uk-time-up-msg',
                    text: UKTimeUpAdmin.warningPast
                }).insertAfter($input.parent());
            }
        } else {
            $input.removeClass(UKTimeUpAdmin.warnClass);
            $msg.remove();
        }
    }
    $(document).on('change keyup', 'input[name="uk_time_up_datetime"]', validate);
    $(document).ready(validate);
})(jQuery);