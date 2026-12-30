<div>
    <h1>{@account~account.create.form.title@}</h1>

    <p>{@account~account.create.form.text@}</p>

    {formfull $form, 'account~createaccount:save'}

    <p><a href="{jurl 'account~createaccount:cancel'}">{@account~account.create.form.cancel@}</a></p>
</div>
