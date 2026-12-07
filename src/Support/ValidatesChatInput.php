<?php

namespace Filament\TeamChat\Support;

trait ValidatesChatInput
{
    protected function validationAttributes(): array
    {
        return [
            'body' => __('team-chat::messages.attribute_message'),
            'replyBody' => __('team-chat::messages.attribute_message'),
            'editBody' => __('team-chat::messages.attribute_message'),
            'files' => __('team-chat::messages.attribute_attachments'),
            'files.*' => __('team-chat::messages.attribute_attachment'),
            'editName' => __('team-chat::messages.channel_name'),
            'editTopic' => __('team-chat::messages.attribute_topic'),
            'newChannelName' => __('team-chat::messages.channel_name'),
        ];
    }
}
