<div>
    <h1>{@account~account.link.form.title@}</h1>

    <p>{$linkText|eschtml}</p>
    <p>{@account~account.link.form.text.notyou@}</p>

    {formfull $form, 'account~linkaccount:check', array('request_id'=>$requestId)}

    <p><a href="{jurl 'account~linkaccount:cancel', array('request_id'=>$requestId)}">{@account~account.link.form.cancel@}</a></p>
</div>
