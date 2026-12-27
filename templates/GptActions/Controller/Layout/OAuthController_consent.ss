<% include GptActions/Controller/OAuthStyle %>
<div class="mcp-oauth">
    <h1>$Title</h1>
    <p><%t GptActions\Controller\OAuthController.SIGNED_IN_AS "Signed in as {member}" member=$MemberName %></p>
    <% if $UnknownHost %>
        <p class="alert alert-warning"><%t GptActions\Controller\OAuthController.UNKNOWN_HOST "We don't recognise this application ({host}). Connect it only if you started this yourself." host=$UnknownHost %></p>
    <% end_if %>

    <form method="post" action="$AuthorizeLink">
        <% loop $Asked %><input type="hidden" name="$Name" value="$Value.ATT"><% end_loop %>
        <input type="hidden" name="SecurityID" value="$SecurityID.ATT">
        <input type="hidden" name="member" value="$MemberID">
        <fieldset>
            <legend><%t GptActions\Controller\OAuthController.CHOOSE "What it may do" %></legend>
            <% loop $Levels %>
                <label>
                    <input type="radio" name="access" value="$Name"<% if $First %> checked<% end_if %>>
                    <span><strong>$Label</strong> <small>$Help</small></span>
                </label>
            <% end_loop %>
        </fieldset>
        <% loop $Options %>
            <label>
                <input type="checkbox" name="$Name" value="1">
                <span><strong>$Label</strong> <small>$Help</small></span>
            </label>
        <% end_loop %>
        <p>
            <%t GptActions\Controller\OAuthController.SHARED "What it reads is shared with {client}. You can disconnect it at any time." client=$ClientName %>
            <a href="$ConnectionsLink"><%t GptActions\Controller\OAuthController.TITLE "Connected assistants" %></a>
            <% if $PolicyLink %>· <a href="$PolicyLink" target="_blank" rel="noopener"><%t GptActions\Controller\OAuthController.POLICY "Privacy policy" %></a><% end_if %>
        </p>
        <button type="submit" name="decision" value="allow" class="btn btn-primary"><%t GptActions\Controller\OAuthController.ALLOW "Connect" %></button>
        <button type="submit" name="decision" value="deny" class="btn btn-secondary"><%t GptActions\Controller\OAuthController.DENY "Cancel" %></button>
    </form>
</div>
