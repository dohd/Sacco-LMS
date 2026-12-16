<script>
/**
 * Jquery Ajax Setup
 **/
$.ajaxSetup({
    headers: {
        'X-CSRF-Token': "{{ csrf_token() }}",   
    }
});

/**
 * Flash Message
 * */
function flashMessage(data) {
    let alert = '';
    let message = '';
    if (data.responseJSON) {
        alert = @json(errorFlashMessage());
        message = data.responseJSON.message;
    } else if(data.message) {
        if (data.status == 'success') {
            alert = @json(successFlashMessage());
            message = data.message;
        } else if (data.status == 'error') {
            alert = @json(errorFlashMessage());
            message = data.message;
        }
    } else {
        alert = @json(errorFlashMessage());
        message = 'Oops! Something went wrong. Please try again later';
    }
    $('div#main').prepend(alert);
    $('div.alert strong').html(message);
    scroll(0,0);  
    setTimeout(() => {
        $('div.alert').remove();
        if (data.redirectTo) location.href = data.redirectTo;
    }, 5000);
}

/**
 * Initiate select2
 **/
function attachSelect2Result($option, result) {
    $option.data('select2-result', result);
    Object.keys(result).forEach(key => $option.attr('data-' + key.replace(/_/g, '-'), result[key]));
}

function bindSelect2ValueChange($select, handler) {
    $select.on('change', handler);
    $select.on('select2:select', function (event) {
        const result = event.params.data || {};
        attachSelect2Result($(this).find('option:selected'), result);
        handler.call(this, event);
    });
    $select.on('select2:clear', handler);
}

function initializeSelect2($select) {
    if (!$select.length || $select.hasClass('select2-hidden-accessible')) return;

    $select.on('select2:select', function(event) {
        attachSelect2Result($(this).find('option:selected'), event.params.data || {});
    });

    const ajaxUrl = $select.data('ajax-url');
    const options = {
        width: '100%',
        allowClear: !$select.prop('required'),
        placeholder: $select.data('placeholder') || 'Select an option',
    };

    if (ajaxUrl) {
        options.minimumInputLength = 0;
        options.ajax = {
            url: ajaxUrl,
            dataType: 'json',
            delay: 250,
            data: params => ({
                q: params.term || '',
                page: params.page || 1,
                active: $select.data('active') || '',
                exclude_member_id: $select.data('exclude-member') || '',
                source_account_id: $select.data('source-account-select')
                    ? $($select.data('source-account-select')).val() || ''
                    : '',
                member_id: $select.data('member-select')
                    ? $($select.data('member-select')).val() || $select.data('member-id') || ''
                    : $select.data('member-id') || '',
                top_up: $select.data('top-up-select') || '',
                minimum_repaid_percentage: $select.data('minimum-repaid-percentage') || '',
            }),
            processResults: response => response,
            cache: true,
        };
    }

    $select.css('width', '100%').select2(options);

    if (ajaxUrl && $select.data('selected-id') && !$select.val()) {
        const selectedParams = {
            id: $select.data('selected-id'),
            active: $select.data('active') || '',
            source_account_id: $select.data('source-account-select')
                ? $($select.data('source-account-select')).val() || ''
                : '',
            member_id: $select.data('member-select')
                ? $($select.data('member-select')).val() || $select.data('member-id') || ''
                : $select.data('member-id') || '',
            top_up: $select.data('top-up-select') || '',
            minimum_repaid_percentage: $select.data('minimum-repaid-percentage') || '',
        };
        $.getJSON(ajaxUrl, selectedParams).done(response => {
            const option = response.results && response.results[0];
            if (!option) return;
            const selected = new Option(option.text, option.id, true, true);
            attachSelect2Result($(selected), option);
            $select.append(selected).trigger('change');
        });
    }
}

$('.select2, .select2-ajax').each(function() {
    initializeSelect2($(this));
});

$(() => {
    /**
     * Global delete via form handler
     **/
    $(document).on('click', '.destroy', function() {
        if ($(this).children('form').length && confirm('Are you sure?')) {
            $(this).children('form').submit();
        }
    });

    /**
     * Persist Bootstrap tab on page refresh
    **/
    $('.nav-tabs .nav-link').on('show.bs.tab', function() {
        localStorage['tabIndex'] = $(this).attr('data-bs-target');
    });
    const tabIndex = localStorage['tabIndex'];
    const activeTab = $('.nav-item button[data-bs-target="'+ tabIndex +'"]');
    if (tabIndex && activeTab.length) activeTab.click(); 
    else $('.nav-tabs .nav-link:first').click();


    /**
     * Quill RichText Editor
     **/
    $('div.richtext').each(function() {
        const editor = new Quill('#'+ $(this).attr('id'), {theme: 'snow'});
    });
    $('div.richtext').on('keyup', function() {
        let inputId = $(this).attr('id').split('_')[0];
        let value = $(this).find('.ql-editor').html();
        if (value == '<p><br></p>') value = '';
        $('#'+inputId).val(value).keyup();
    });
});

/**
 * Propagating routes from the child frame to the parent
 * */
$(document).ready(function () {
  if (window.parent !== window) {
    window.parent.postMessage({
      type: 'ROUTE_CHANGE',
      path: window.location.pathname + window.location.search
    }, '*');
  }
});

</script>
