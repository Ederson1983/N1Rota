<?php

namespace App\Domain\Finance\Enums;

/** As 8 categorias de despesas pessoais do Rota Livre, com suas subcategorias (SUBCATS). */
enum PersonalExpenseCategory: string
{
    case Housing = 'housing';
    case Utilities = 'utilities';
    case Food = 'food';
    case Health = 'health';
    case Education = 'education';
    case Leisure = 'leisure';
    case PersonalTransport = 'personal_transport';
    case Other = 'other';

    /** @return list<string> */
    public function subcategories(): array
    {
        return match ($this) {
            self::Housing => ['Aluguel/Prestação', 'Condomínio', 'IPTU', 'Reforma/Manutenção'],
            self::Utilities => ['Luz', 'Água', 'Gás', 'Internet', 'Telefone celular', 'Streaming', 'TV a cabo', 'Outros'],
            self::Food => ['Supermercado', 'Açougue', 'Feira/Hortifruti', 'Padaria', 'Refeições fora', 'Outros'],
            self::Health => ['Plano de saúde', 'Medicamentos', 'Consultas', 'Exames', 'Academia', 'Outros'],
            self::Education => ['Escola dos filhos', 'Faculdade', 'Cursos', 'Material escolar', 'Outros'],
            self::Leisure => ['Passeios', 'Jogos/Hobbies', 'Roupas', 'Outros'],
            self::PersonalTransport => ['Combustível pessoal', 'Transporte público', 'App passageiro', 'Outros'],
            self::Other => ['Presentes', 'Doações', 'Pet', 'Outros'],
        };
    }
}
