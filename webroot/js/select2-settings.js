$(document).ready(function() {
    $('select:not(.button)').select2({
        minimumResultsForSearch: 10,
        width: '100%',
        templateResult: function (data) {    
            // We only really care if there is an element to pull classes and styles from
            if (!data.element) {
                return data.text;
            }

            var $element = $(data.element);

            var $wrapper = $('<span style="' + $element[0].style.cssText + '"></span>');
            $wrapper.addClass($element[0].className);

            $wrapper.text(data.text);

            return $wrapper;
        }
    });

    // A label opens what it labels. Left to the browser, it would open the list of the native
    // select that Select2 hides, just under the label.
    $(document).on('click', 'label[for]', function (event) {
        var $select = $(document.getElementById(this.htmlFor));

        if ($select.is('select:enabled') && $select.hasClass('select2-hidden-accessible')) {
            event.preventDefault();
            $select.trigger('focus').select2('open');
        }
    });
});