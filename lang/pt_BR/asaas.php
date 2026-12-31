<?php

return [
    'payment_conflict' => 'A referência desta cobrança já está em uso com dados diferentes ou não pôde ser vinculada com segurança.',
    'payment_uncertain' => 'Há uma tentativa de cobrança em andamento ou sem confirmação. Não será criada outra cobrança automaticamente.',
    'payment_customer_unavailable' => 'O cliente precisa ter um vínculo válido e atualizado com esta conta Asaas antes da cobrança.',
    'customer_connected' => 'Cliente vinculado à conta Asaas com sucesso.',
    'customer_missing' => 'O cadastro vinculado não está mais disponível no Asaas. Confira antes de criar outro cadastro.',
    'customer_ambiguous' => 'Há mais de um cadastro para este documento no Asaas. Resolva a duplicidade antes de vincular.',
    'customer_document_changed' => 'O documento do cliente mudou após o início do vínculo. Revise o cadastro antes de continuar.',
    'customer_uncertain' => 'Há uma tentativa de cadastro em andamento ou sem confirmação. Não será enviado outro cadastro automaticamente.',
    'customer_conflict' => 'Não foi possível confirmar um vínculo único e consistente para este cliente nesta conta Asaas.',
    'customer_consulted' => 'Cadastro do cliente no Asaas consultado com sucesso.',
    'listed' => 'Conexões Asaas consultadas com sucesso.',
    'connected' => 'Conta Asaas conectada com sucesso.',
    'disconnected' => 'Conta Asaas desconectada deste sistema. A conta no Asaas não foi encerrada.',
    'different_account' => 'Use uma chave da mesma conta Asaas já vinculada a este ambiente.',
    'account_unavailable' => 'Não foi possível vincular essa conta Asaas ao profissional.',
    'connection_changed' => 'A conexão mudou durante a validação. Consulte o estado atual antes de tentar novamente.',
    'unavailable' => 'Não foi possível concluir a operação no Asaas. Tente novamente mais tarde.',
    'invalid_credentials' => 'A chave não foi aceita pelo Asaas. Verifique o ambiente e as permissões necessárias para esta operação.',
];
