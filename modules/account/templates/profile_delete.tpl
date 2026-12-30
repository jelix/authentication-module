<div>
    <h3>{@account~account.profile.delete.title@}</h3>

    <p>{$deleteText|eschtml}</p>

    {formfull $form, 'account~profile:confirmdelete'}

    <p><a href="{jurl 'account~profile:index'}">{@account~account.cancel.and.back.to.profile@}</a></p>
</div>
