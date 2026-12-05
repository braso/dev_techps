<?php
    /* Modo debug
        ini_set("display_errors", 1);
        error_reporting(E_ALL);
    //*/
    
    require_once "../load_env.php";
    require_once "lib.php";

    // Auto-create pont_tx_fotoPlaca column if not exists
    try {
        $check = get_data("SHOW COLUMNS FROM ponto LIKE 'pont_tx_fotoPlaca'");
        if (empty($check)) {
            insert_data("ALTER TABLE ponto ADD pont_tx_fotoPlaca VARCHAR(255) NULL", []);
        }
    } catch (Exception $e) {}

    // 1. Login padrão com usuário e senha
    function make_login(){
        $msg = "";

        if(empty($_POST["username"])){
            $msg = 'Please Enter Login Details';
        }elseif(empty($_POST["password"])){
            $msg = 'Please Enter Password Details';
        }

        if(!empty($msg)){
            http_response_code(400);
            header('Content-Type: application/json');
            echo json_encode(["status" => "error", "message" => $msg]);
            exit;
        }
            
        $data = get_data(
            "SELECT user_tx_senha, user_nb_id, user_tx_nome FROM user 
            WHERE user_tx_status = 'ativo' AND user_tx_login = ?;",
            [trim($_POST["username"])]
        );
    
        if(empty($data)){
            $msg = 'Wrong Username Address';
        } elseif($data[0]['user_tx_senha'] !== md5($_POST['password'])){
            $msg = 'Wrong Password';
        }
    
        if(!empty($msg)){
            http_response_code(401);
            header('Content-Type: application/json');
            echo json_encode(["status" => "error", "message" => $msg]);
            exit;
        }
    
        $userData = $data[0];
        unset($userData['user_tx_senha']);

        $token = makeToken((object)$userData, $_ENV["APP_KEY"]);

        http_response_code(200);
        header('Content-Type: application/json');
        echo json_encode(["status" => "success", "id" => $userData['user_nb_id'], "token" => $token]);
        exit;
    }

    // 2. LOGIN 2FA - ETAPA 1 (Valida Senha e devolve exigências biométricas)
    function make_login_step1(){
        $msg = "";
        if(empty($_POST["username"]) || empty($_POST["password"])){
            $msg = 'Please Enter Login Details';
        } else {
            $data = get_data(
                "SELECT user_tx_senha, user_nb_id, user_tx_nome, user_nb_rfid, user_nb_digital 
                FROM user 
                WHERE user_tx_status = 'ativo' AND user_tx_login = ?;",
                [trim($_POST["username"])]
            );

            if(empty($data)){
                $msg = 'Wrong Username Address';
            } elseif($data[0]['user_tx_senha'] !== md5($_POST['password'])){
                $msg = 'Wrong Password';
            }
        }

        if(!empty($msg)){
            http_response_code(401);
            header('Content-Type: application/json');
            echo json_encode(["status" => "error", "message" => $msg]);
            exit;
        }

        $userData = $data[0];
        unset($userData['user_tx_senha']); // PROTEÇÃO
        
        $token = makeToken((object)$userData, $_ENV["APP_KEY"]);
        
        http_response_code(200);
        header('Content-Type: application/json');
        echo json_encode(["status" => "success", "id" => $userData['user_nb_id'], "token" => $token]);
        exit;
    }

    // 5. ACESSO RÁPIDO: Apenas Digital (Raspberry/Catraca)
    function login_direto_digital(){
        $msg = "";
        if(empty($_POST["digital_id"])) {
            $msg = 'Forneca a Digital';
        } else {
            $data = get_data(
                "SELECT u.user_nb_id, u.user_tx_nome 
                FROM user u JOIN digital d ON u.user_nb_digital = d.digital_nb_id
                WHERE u.user_tx_status = 'ativo' AND d.digital_nb_id = ?;",
                [$_POST["digital_id"]]
            );
            if(empty($data)) $msg = 'Digital invalida';
        }

        if(!empty($msg)) { header("HTTP/1.1 204 No Content"); echo $msg; die(); }
        
        $token = makeToken((object)$data[0], $_ENV["APP_KEY"]);
        http_response_code(200);
        header('Content-Type: application/json');
        echo json_encode(["status" => "success", "id" => $data[0]['user_nb_id'], "token" => $token]);
        exit;
    };

    function make_login_se(){
        $json_recebido = file_get_contents('php://input');
        $_POST = json_decode($json_recebido, true);
        
        header('Content-Type: application/json');

        $msg = "";

        if(empty($_POST["username"]) || empty($_POST["password"])){
            http_response_code(400);
            echo json_encode(['error' => 'Missing credentials']);
            exit;
        }
            
        $data = get_data(
            "SELECT 
                user_nb_id id, user_tx_nome nome, user_tx_login login, 
                user_tx_senha senha, rfids_tx_uid rfid, rfids_tx_status status_rfid 
            FROM user 
            LEFT JOIN rfids ON user_nb_id = rfids_nb_user_id
            WHERE user_tx_status = 'ativo'
            AND user_tx_login = ?;",
            [$_POST["username"]]
        );

        if(empty($data) || ($data[0]['senha'] !== md5($_POST['password']) && $data[0]['senha'] !== $_POST['password'])){
            http_response_code(401);
            echo json_encode(['error' => 'Invalid username or password']);
            exit;
        }

        $data = $data[0];
        
        $token = makeToken((object)$data,$_ENV["APP_KEY"]);
        
        $data['token'] = $token;

        header('Content-Type: application/json');
        echo json_encode($data);
    }
    
    function make_login_rfid(){
        
        $json_recebido = file_get_contents('php://input');

        // Transforma o JSON em um array associativo do PHP
        $_POST = json_decode($json_recebido, true);
        
        if(empty($_POST["rfid"])){
            $msg = 'rfid is missing';
            echo $msg;
            exit;
        }

        $data = get_data(
            "SELECT user_nb_id id, user_tx_nome nome, user_tx_login login,
            user_tx_senha senha, rfids_tx_uid rfid, rfids_tx_status status_rfid 
            FROM user 
            INNER JOIN rfids ON user_nb_id = rfids_nb_user_id
            WHERE user_tx_status = 'ativo'
            AND rfids_tx_status = 'ativo'
            AND rfids_tx_uid = ?;",
            [trim($_POST["rfid"])]
        );

        if(empty($data)){
            $msg = 'RFID tag not found';
            
            echo $msg;
            die();
        }

        $data = $data[0];
        unset($userData['senha']); //proteção

        $token = makeToken((object)$data,$_ENV["APP_KEY"]);
        
        $data['token'] = $token;

        http_response_code(200);
        header('Content-Type: application/json');
        echo json_encode($data);
        exit;
    }

    /**
     * Garante que o usuario informado na requisicao (userID / id / rota) e o
     * mesmo do token. Devolve o id do usuario a usar.
     *
     * Antes o begin/finish aceitavam qualquer userID: o app autenticado como
     * um funcionario podia gravar ponto na matricula de outro, e o ponto saia
     * com matricula de um e pont_nb_userCadastro de outro (ex.: o app trocou
     * o token global no meio do sync offline). Agora a identidade vem do
     * token; um userID diferente e recusado com 403 em vez de gravado.
     *
     * Tokens sem user_id (login RFID/SE do embarcado, que monta o token com
     * chaves id/nome) seguem como antes, para nao derrubar esses aparelhos.
     */
    function ws_usuario_autorizado($decoded, $userIdInformado = null): int{
        $usuarioToken = intval($decoded->data->user_id ?? 0);
        $informado = ($userIdInformado === null || $userIdInformado === "")? 0: intval($userIdInformado);

        if($usuarioToken > 0 && $informado > 0 && $informado !== $usuarioToken){
            http_response_code(403);
            echo "Forbidden: userID does not match the authenticated user";
            exit;
        }

        return ($usuarioToken > 0)? $usuarioToken: $informado;
    }


    function get_user($userid = null){

        try{
            $decoded = validate_token($_ENV["APP_KEY"]);
        }catch(Exception $e){
            die($e->getMessage());
        }

        $userid = ws_usuario_autorizado($decoded, $userid);
        
        $query = 
            "SELECT 
                DISTINCT user_nb_id						AS id, 
                COALESCE(user_tx_nome,enti_tx_nome)		AS name,
                enti_tx_matricula						AS registration,
                COALESCE(e.empr_tx_nome)				AS company,
                COALESCE(user_tx_cpf,enti_tx_cpf)		AS cpf,
                COALESCE(user_tx_rg)					AS rg,
                enti_tx_cnhRegistro						AS cnh,
                user_tx_email							AS email,
                user_tx_nivel							AS role,
                user_tx_foto							AS avatar,
                user_tx_nascimento						AS birthdate,
                CASE
					WHEN ce.cida_nb_id IS NOT NULL THEN CONCAT(ce.cida_tx_nome, '/', ce.cida_tx_uf)
					WHEN cu.cida_nb_id IS NOT NULL THEN CONCAT(cu.cida_tx_nome, '/', cu.cida_tx_uf)
				END										AS city
            FROM user u
                LEFT JOIN entidade enti ON u.user_nb_entidade = enti.enti_nb_id
                    AND u.user_nb_entidade IS NOT NULL
                LEFT JOIN empresa e ON enti_nb_empresa = e.empr_nb_id
                    AND u.user_nb_entidade IS NOT NULL
                LEFT JOIN cidade ce ON enti.enti_nb_cidade = ce.cida_nb_id
                LEFT JOIN cidade cu ON u.user_nb_cidade = cu.cida_nb_id
                WHERE u.user_tx_status = 'ativo'
                	AND u.user_nb_id = {$userid}"
        ;
        
        $data = get_data($query);
        if(empty($data)){
            // header('HTTP/1.0 400 Bad Request');
            echo "User does not exists";
            exit;
        }

        echo json_encode($data);
        exit;
    }

    function get_journeys($userid = null){
        try{
            $decoded = validate_token($_ENV["APP_KEY"]);
        }catch(Exception $e){
            die($e->getMessage());
        }
        
        if(empty($userid)){
            $userid = $decoded->data->user_id;
        }

        $data = get_user_journeys($userid);
        if(empty($data)){
            // header('HTTP/1.0 400 Bad Request');
            echo json_encode([]);
            exit;
        }

        echo json_encode($data);
        exit;
    }

    function refresh(){
        try{
            $decoded = validate_token($_ENV["APP_KEY"]);
        }catch(Exception $e){
            die($e->getMessage());
        }

        $token = makeToken($decoded->data, $_ENV["APP_KEY"]);
        echo $token;
        
        exit;
    }

    function get_plates($userId = null){
        try{
            $decoded = validate_token($_ENV["APP_KEY"]);
        }catch(Exception $e){
            die($e->getMessage());
        }

        $userId = ws_usuario_autorizado($decoded, $userId);

        /* Placa compartilhada aparece para funcionarios de todas as empresas.
           Se o ALTER nao passar (banco sem permissao), a clausula fica de
           fora: melhor o app listar so as placas da empresa do que a consulta
           quebrar e o motorista ficar sem placa nenhuma para escolher. */
        $colCompartilhada = get_data("SHOW COLUMNS FROM placa LIKE 'plac_tx_compartilhada'");
        if(empty($colCompartilhada)){
            insert_data("ALTER TABLE placa ADD COLUMN plac_tx_compartilhada VARCHAR(3) NOT NULL DEFAULT 'nao'", []);
            $colCompartilhada = get_data("SHOW COLUMNS FROM placa LIKE 'plac_tx_compartilhada'");
        }
        $filtroCompartilhada = empty($colCompartilhada)? "": "p.plac_tx_compartilhada = 'sim' OR ";

        $data = get_data(
            "SELECT p.plac_nb_id AS id, p.plac_tx_placa AS plate, p.plac_tx_modelo AS model
            FROM placa p
            WHERE {$filtroCompartilhada}(
                p.plac_nb_empresa IS NOT NULL
                AND p.plac_nb_empresa = (
                    SELECT e.enti_nb_empresa FROM entidade e
                    JOIN user u ON u.user_nb_entidade = e.enti_nb_id
                    WHERE u.user_nb_id = ?
                )
            )
            OR (
                p.plac_nb_entidade IS NOT NULL
                AND p.plac_nb_entidade = (
                    SELECT u.user_nb_entidade FROM user u WHERE u.user_nb_id = ?
                )
            )
            ORDER BY p.plac_tx_placa ASC",
            [$userId, $userId]
        );

        header('Content-Type: application/json');
        echo json_encode($data ?: []);
        exit;
    }

    function begin_journey(){
        try{
            $decoded = validate_token($_ENV["APP_KEY"]);
        }catch(Exception $e){
            die($e->getMessage());
        }
		
        if(empty($_POST)){
            $putfp = fopen('php://input', 'r');
            $putdata = '';
            
            while($data = fread($putfp, 1024)){
                $putdata .= $data;
            }

            fclose($putfp);
            $requestdata = json_decode($putdata);
            
            $_POST = get_object_vars($requestdata);
        }

        if(!empty($_POST["id"])){
            $_POST["userID"] = $_POST["id"];
        }

        if(empty($_POST["type"])){
            $_POST["type"] = "journey";
        }
        
        //Check mandatory fields{
            if(empty($_POST["userID"]) || empty($_POST["startDateTime"])){
                // header('HTTP/1.0 400 Bad Request');
                echo "Bad Request: missing values (userID, startDateTime)";
                exit;
            }
            $_POST["userID"] = ws_usuario_autorizado($decoded, $_POST["userID"]);
            if(!in_array($_POST["type"], ["journey", "break"])){
                // header('HTTP/1.0 400 Bad Request');
                echo "Bad Request: type value";
                exit;
            }
            if(empty($_POST['breakType'])){
                $_POST['breakType'] = 'jornada';
            }
        //}

        $_POST["startDateTime"] = substr($_POST["startDateTime"], 0, 16);

        //Check if user has entity{
            $entity = 
                "SELECT * from entidade e
                    join user u on u.user_nb_entidade = e.enti_nb_id
                    where e.enti_tx_status = 'ativo' AND u.user_tx_status = 'ativo'
                    AND u.user_nb_id = {$_POST["userID"]}"
            ;
            $entity = get_data($entity);
            if(empty($entity)){
                // header('HTTP/1.0 400 Bad Request');
                echo "User Id does not have entity";
                exit;
            }
            $entity = $entity[0];
        //}
		

        //Check if break type (macro) exists{
            $macro = 
                "SELECT * from macroponto
                    WHERE macr_tx_status = 'ativo'
                        AND lower(macr_tx_nome) LIKE '"."in%cio%".strtolower($_POST["breakType"])."'";
            ;
            $macro = get_data($macro);
            if(empty($macro)){
                // header('HTTP/1.0 400 Bad Request');
                echo "Break type not found";
                exit;
            }
            $macro = $macro[0];
        //}
		

        //Check if startDateTime is correctly formatted{
            if(!preg_match("/\d{4}-\d{2}-\d{2} \d{2}:\d{2}/", $_POST['startDateTime'])){
                // header('HTTP/1.0 400 Bad Request');
                echo "Bad date formatting.";
                exit;
            }
        //}

        
        $macroid = $macro["macr_tx_codigoInterno"];
        $outerid = $macro["macr_tx_codigoExterno"];
        $macroName = explode(" ", $macro["macr_tx_nome"]);
        unset($macroName[0]);
        unset($macroName[1]);
        $macroName = implode(" ", $macroName);

        if($_POST["type"] == "break"){
            //Check mandatory fields
            if(empty($_POST["journeyID"]) || empty($_POST["breakType"])){
                // header('HTTP/1.0 400 Bad Request');
                echo "Bad Request missing values (journeyID, breakType)";
                exit;
            }

            //Check if there is an open journey with this id{
                $query = 
                    "SELECT * FROM ponto
                        JOIN macroponto ON pont_tx_tipo = macr_tx_codigoInterno
                        WHERE pont_tx_status = 'ativo' AND macr_tx_status = 'ativo'
                            AND pont_tx_matricula = ?
                            AND pont_nb_id >= ?
                            AND pont_tx_data <= STR_TO_DATE(?, '%Y-%m-%d %H:%i:%s')
                            AND lower(macr_tx_nome) LIKE '%jornada%'
                        ORDER BY pont_tx_data DESC
                        LIMIT 1;"
                ;
                $openJourney = get_data($query, [
                    $entity['enti_tx_matricula'],
                    $_POST['journeyID'],
                    $_POST['startDateTime'].":59"
                ]);
                $openJourney = !empty($openJourney)? $openJourney[0]: $openJourney;
                if(empty($openJourney) || is_numeric(strpos(strtolower($openJourney['macr_tx_nome']), 'fim'))){
                    // header('HTTP/1.0 400 Bad Request');
                    echo "Open journey not found";
                    exit;
                }
            //}

            //Check if there is an open break before trying to insert another opening{
                $lastBreakOpeningQuery = 
                    "SELECT *, (macr_tx_nome like '%inicio%') as open_break FROM ponto
                        JOIN macroponto ON pont_tx_tipo = macr_tx_codigoInterno
                        WHERE pont_tx_status = 'ativo' AND macr_tx_status = 'ativo'
                            AND pont_tx_matricula = ?
                            AND pont_tx_data <= STR_TO_DATE(?, '%Y-%m-%d %H:%i:%s')
                            AND lower(macr_tx_nome) != 'inicio de jornada'
                        ORDER BY pont_tx_data DESC
                        LIMIT 1;"
                ;

                $lastBreakOpening = get_data($lastBreakOpeningQuery, [
                    $entity["enti_tx_matricula"],
                    $_POST["startDateTime"].":59"
                ])[0];
                if(!empty($lastBreakOpening) && $lastBreakOpening['open_break']){
                    // header('HTTP/1.0 400 Bad Request');
                    echo "Breakpoint open without closing previous one.|" . $lastBreakOpening["pont_nb_id"];
                    exit;
                }
            //}
        }elseif($_POST["type"] == "journey"){

            $lastJourney = get_data(
                "SELECT *, (lower(macr_tx_nome) like '%inicio%') as open_journey FROM ponto
                    JOIN macroponto ON pont_tx_tipo = macr_tx_codigoInterno
                    WHERE pont_tx_status = 'ativo' AND macr_tx_status = 'ativo'
                        AND pont_tx_matricula = ?
                        AND macr_tx_nome LIKE '%jornada%'
                        AND pont_tx_data <= STR_TO_DATE(?, '%Y-%m-%d %H:%i:%s')
                    ORDER BY pont_tx_data DESC
                    LIMIT 1;",
                [$entity["enti_tx_matricula"], $_POST["startDateTime"].":59"]
            );

            if($lastJourney[0]['open_journey']){
                // header('HTTP/1.0 400 Bad Request');
                if(substr($lastJourney[0]['pont_tx_data'], 0, strlen($lastJourney[0]['pont_tx_data'])-3) == $_POST["startDateTime"]){
                    echo intval($lastJourney[0]["pont_nb_id"]);
                }else{
                    echo "Journey open without closing previous one.|" . $lastJourney[0]["pont_nb_id"];
                }
                exit;
            }
        }else{
            // header('HTTP/1.0 400 Bad Request');
            echo "Type not found";
            exit;
        }

        //Confere se já tem um ponto no mesmo minuto, e adiciona aos segundos como índice de ordenação{
            
            $pontoMesmoMinuto = get_data(
                "SELECT * FROM ponto 
                    WHERE pont_tx_status = 'ativo'
                        AND pont_tx_matricula = ?
                        AND pont_tx_data LIKE ?
                    ORDER BY pont_tx_data DESC
                    LIMIT 1;",
                [$entity['enti_tx_matricula'], "%".$_POST["startDateTime"]."%"]
            );
            $pontoMesmoMinuto = !empty($pontoMesmoMinuto)? $pontoMesmoMinuto[0]: $pontoMesmoMinuto;

            
            if(!empty($pontoMesmoMinuto["pont_tx_data"])){
                if($pontoMesmoMinuto["pont_tx_tipo"] == $macroid){
                    echo "Same register already sent.";
                    exit;
                }
                $indiceSeg = intval(substr($pontoMesmoMinuto["pont_tx_data"], -2))+1;
                $_POST["startDateTime"] = $_POST["startDateTime"].":".sprintf('%02d', $indiceSeg);
            }
        //}

        $fotoPlacaPath = null;
        if (!empty($_POST["placaPhoto"])) {
            $base64 = $_POST["placaPhoto"];
            if (strpos($base64, 'base64,') !== false) $base64 = substr($base64, strpos($base64, 'base64,') + 7);
            $imgData = base64_decode($base64);
            if ($imgData !== false) {
                $uploadDir = __DIR__ . "/../uploads/placa/";
                if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);
                $fileName = "placa_{$entity['enti_tx_matricula']}_" . date("YmdHis") . ".jpg";
                file_put_contents($uploadDir . $fileName, $imgData);
                $fotoPlacaPath = "uploads/placa/" . $fileName;
            }
        }

        $ponto = [
            "pont_nb_userCadastro" => $decoded->data->user_id,
            "pont_tx_dataCadastro" => date("Y-m-d H:i:s"),
            "pont_tx_matricula" => $entity["enti_tx_matricula"],
            "pont_tx_data" => $_POST["startDateTime"],
            "pont_tx_tipo" => $macroid,
            "pont_nb_motivo" => null,
            "pont_tx_descricao" => null,
            "pont_tx_latitude" => (!empty($_POST["latitude"])? $_POST["latitude"]: null),
            "pont_tx_longitude" => (!empty($_POST["longitude"])? $_POST["longitude"]: null),
            "pont_tx_status" => 'ativo',
            "pont_tx_justificativa" => null,
            "pont_tx_placa" => (!empty($_POST["placa"])? $_POST["placa"]: null),
            "pont_tx_fotoPlaca" => $fotoPlacaPath
        ];

        $query =
            "INSERT INTO ponto (
                ".implode(", ", array_keys($ponto))."
            ) VALUES (
                :".implode(", :", array_keys($ponto))."
            )"
        ;

        $result = insert_data($query,$ponto);

		if($_POST["type"] == "break"){
			$result = "Break begin registered successfully.";
		}
		
        echo $result;
        exit;
    }

    function finish_journey(){
        try{
            $decoded = validate_token($_ENV["APP_KEY"]);
        }catch(Exception $e){
            die($e->getMessage());
        }
        
        $putfp = fopen('php://input', 'r');
        $putdata = "";
        
        while($data = fread($putfp, 1024)){
            $putdata .= $data;
        }
        fclose($putfp);

        $requestdata = json_decode($putdata);
		
		if(empty($requestdata)){
			parse_str($putdata, $putdata);
			$requestdata = (object)$putdata;
		}

        //Check mandatory fields{
            if(empty($requestdata->userID) || empty($requestdata->endDateTime) || empty($requestdata->journeyID)){
                // header('HTTP/1.0 400 Bad Request');
                echo "Bad Request missing values (userID, endDateTime, journeyID)";
                exit;
            }
            $requestdata->userID = ws_usuario_autorizado($decoded, $requestdata->userID);
            if(empty($requestdata->type)){
                $requestdata->type = 'journey';
            }
            if(empty($requestdata->breakType)){
                $requestdata->breakType = 'jornada';
            }
        //}

        $requestdata->endDateTime = substr($requestdata->endDateTime, 0, 16);

        $userEntityRegistry = get_data(
            "SELECT entidade.enti_tx_matricula FROM entidade 
                JOIN user ON enti_nb_id = user_nb_entidade
                WHERE user_tx_status = 'ativo'
                    AND user_nb_id = ?",
            [$requestdata->userID]
        )[0];
        
        //Check if there's an open journey{
            $query = 
                "SELECT * from ponto
                    where pont_tx_status = 'ativo'
                        AND pont_tx_matricula = ?
                        AND pont_tx_data <= STR_TO_DATE(?, '%Y-%m-%d %H:%i:%s')
                        AND pont_nb_id = ?";
            $jornadaAberta = get_data($query, [
                $userEntityRegistry["enti_tx_matricula"],
                $requestdata->endDateTime.":59",
                ($requestdata->journeyID?? -1)
            ]);
            
            if(empty($jornadaAberta)){
                // header('HTTP/1.0 400 Bad Request');
                echo "Open journey not found";
                exit;
            }
        //}

        //Check if endDateTime is correctly formatted{
            if(!preg_match("/\d{4}-\d{2}-\d{2} \d{2}:\d{2}/", $requestdata->endDateTime)){
                // header('HTTP/1.0 400 Bad Request');
                echo "Bad date formatting.";
                exit;
            }
        //}

        $macroAbertura = get_data(
            "SELECT * FROM macroponto 
                WHERE macr_tx_status = 'ativo'
                    AND lower(macr_tx_nome) LIKE CONCAT('%inicio%', ?)",
            [strtolower($requestdata->breakType)]
        )[0];
        $macroFechamento = get_data(
            "SELECT * FROM macroponto 
                WHERE macr_tx_status = 'ativo'
                    AND lower(macr_tx_nome) LIKE CONCAT('%fim%', ?)",
            [strtolower($requestdata->breakType)]
        )[0];

        //Check if there's an open interval before trying to close{
            $lastRegisterQuery = 
                "SELECT *, (macr_tx_nome like '%inicio%') as open_break FROM ponto
                    JOIN macroponto ON pont_tx_tipo = macr_tx_codigoInterno
                    WHERE pont_tx_status = 'ativo' AND macr_tx_status = 'ativo'
                        AND pont_tx_matricula = ?
                        AND pont_tx_data <= STR_TO_DATE(?, '%Y-%m-%d %H:%i:%s')
                        ".(
                            ($requestdata->breakType != "jornada")?
                                "AND lower(macr_tx_nome) != 'inicio de jornada'": 
                                ""
                        )."
                    ORDER BY pont_tx_data DESC
                    LIMIT 1;"
            ;

            $lastRegister = get_data($lastRegisterQuery, [
                $userEntityRegistry["enti_tx_matricula"],
                $requestdata->endDateTime.":59"
            ]);
            $lastRegister = $lastRegister[0];

            $msg = '';
            if($requestdata->type != "journey"){
                if(empty($lastRegister['open_break']) || $lastRegister['open_break'] == 0){
                    $msg = "No breakpoint open to close.";
                }elseif($lastRegister['pont_tx_tipo'] != $macroAbertura['macr_tx_codigoInterno']){
                    $msg = "Breakpoint type different from the open one.";
                }
            }else{
                $lastPoint = get_data(
                    "SELECT * FROM ponto 
                        JOIN macroponto ON pont_tx_tipo = macr_tx_codigoInterno
                        WHERE pont_tx_status = 'ativo' AND macr_tx_status = 'ativo'
                            AND pont_tx_matricula = ?
                        ORDER BY pont_tx_data DESC
                        LIMIT 1",
                    [$userEntityRegistry["enti_tx_matricula"]]
                );
                $lastPoint = !empty($lastPoint)? $lastPoint[0]: null;
                if(!empty($lastPoint) && is_numeric(strpos(strtolower($lastPoint['macr_tx_nome']), 'inicio')) && strtolower($lastPoint['pont_tx_tipo']) != $macroAbertura['macr_tx_codigoInterno']){
                    $msg = "Trying to close journey with an open breakpoint.";
                }elseif(strtolower($lastPoint['macr_tx_nome']) == 'fim de jornada'){
                    $msg = "Trying to close an already closed journey.";
                }
            }

            if(!empty($msg)){
                // header('HTTP/1.0 400 Bad Request');
                echo $msg;
                exit;
            }
        //}

        //Confere se já tem um ponto no mesmo minuto, e adiciona aos segundos como índice de ordenação{
            $pontoMesmoMinuto = get_data(
                "SELECT * FROM ponto 
                    WHERE pont_tx_status = 'ativo'
                        AND pont_tx_matricula = ?
                        AND pont_tx_data LIKE ?
                    ORDER BY pont_tx_data DESC
                    LIMIT 1;",
                [$userEntityRegistry["enti_tx_matricula"], "%".$requestdata->endDateTime."%"]
            );
            $pontoMesmoMinuto = !empty($pontoMesmoMinuto)? $pontoMesmoMinuto[0]: $pontoMesmoMinuto;
            

            if(!empty($pontoMesmoMinuto["pont_tx_data"])){
                if($pontoMesmoMinuto["pont_tx_tipo"] == $macroFechamento["macr_tx_codigoInterno"]){
                    echo "Same register already sent.";
                    exit;
                }
                $indiceSeg = intval(substr($pontoMesmoMinuto["pont_tx_data"], -2))+1;
                $requestdata->endDateTime = $requestdata->endDateTime.":".sprintf('%02d', $indiceSeg);
            }
        //}

        $fotoPlacaPath = null;
        if (!empty($requestdata->placaPhoto)) {
            $base64 = $requestdata->placaPhoto;
            if (strpos($base64, 'base64,') !== false) $base64 = substr($base64, strpos($base64, 'base64,') + 7);
            $imgData = base64_decode($base64);
            if ($imgData !== false) {
                $uploadDir = __DIR__ . "/../uploads/placa/";
                if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);
                $fileName = "placa_{$userEntityRegistry['enti_tx_matricula']}_" . date("YmdHis") . ".jpg";
                file_put_contents($uploadDir . $fileName, $imgData);
                $fotoPlacaPath = "uploads/placa/" . $fileName;
            }
        }

        $ponto = [
            "pont_nb_userCadastro"  => $decoded->data->user_id,
            "pont_tx_dataCadastro"  => date("Y-m-d H:i:s"),
            "pont_tx_matricula"     => $userEntityRegistry["enti_tx_matricula"],
            "pont_tx_data"          => $requestdata->endDateTime,
            "pont_tx_tipo"          => $macroFechamento["macr_tx_codigoInterno"],
            "pont_nb_motivo"        => null,
            "pont_tx_descricao"     => null,
            "pont_tx_latitude"      => (!empty($requestdata->latitude)? $requestdata->latitude: null),
            "pont_tx_longitude"     => (!empty($requestdata->longitude)? $requestdata->longitude: null),
            "pont_tx_status"        => 'ativo',
            "pont_tx_justificativa" => null,
            "pont_tx_placa"         => (!empty($requestdata->placa)? $requestdata->placa: null),
            "pont_tx_fotoPlaca"     => $fotoPlacaPath
        ];

        $query =
            "INSERT INTO ponto (
                ".implode(", ", array_keys($ponto))."
            ) VALUES (
                :".implode(", :", array_keys($ponto))."
            )"
        ;
        
        $result = insert_data($query, $ponto);
        if($requestdata->type == "break"){
			$result = "Break finish registered successfully.";
		}
        echo $result;
        exit;
    }

    function delLastRegister(int $userId){
        /* Apagava o ultimo ponto de qualquer matricula sem token nenhum. */
        try{
            $decoded = validate_token($_ENV["APP_KEY"]);
        }catch(Exception $e){
            die($e->getMessage());
        }
        $userId = ws_usuario_autorizado($decoded, $userId);

        $userEntityRegistry = get_data(
            "SELECT entidade.enti_tx_matricula FROM entidade 
                JOIN user ON enti_nb_id = user_nb_entidade
                WHERE user_tx_status = 'ativo'
                    AND user_nb_id = ?",
            [$userId]
        )[0];
        return delete_last($userEntityRegistry["enti_tx_matricula"]);
    }

    // =====================================================================
    // ASSINATURA ELETRÔNICA (app) — documentos pendentes de assinatura
    // Rotas (ws/index.php):
    //   GET /ws/signatures/{userId}          lista de pendências
    //   GET /ws/signatures/{userId}/count    {pendentes, nao_lidas}
    //   PUT /ws/signatures/{assinanteId}/read marca como lida no app
    // A assinatura em si continua na página web assinar_via_link.php (token).
    // =====================================================================

    function signatures_ensure_schema(){
        try{
            $col = get_data("SHOW COLUMNS FROM assinantes LIKE 'app_lida_em'");
            if(empty($col)){
                insert_data("ALTER TABLE assinantes ADD COLUMN app_lida_em DATETIME NULL DEFAULT NULL", []);
            }
        }catch(Exception $e){}
        // Marca como 'expirado' solicitações pendentes com prazo vencido
        try{
            $st = get_data("SHOW COLUMNS FROM solicitacoes_assinatura LIKE 'status'");
            $type = strval($st[0]["Type"] ?? "");
            if(stripos($type, "enum(") === 0 && stripos($type, "'expirado'") === false){
                $novo = substr($type, 0, -1) . ",'expirado')";
                $null = (strtoupper(strval($st[0]["Null"] ?? "")) === "YES") ? "NULL" : "NOT NULL";
                $def = isset($st[0]["Default"]) && $st[0]["Default"] !== null ? " DEFAULT '" . addslashes(strval($st[0]["Default"])) . "'" : "";
                insert_data("ALTER TABLE solicitacoes_assinatura MODIFY COLUMN status {$novo} {$null}{$def}", []);
            }
            insert_data(
                "UPDATE solicitacoes_assinatura SET status = 'expirado'
                 WHERE LOWER(TRIM(status)) IN ('pendente','em_progresso')
                   AND expires_at IS NOT NULL AND expires_at <> '0000-00-00 00:00:00'
                   AND expires_at < UTC_TIMESTAMP()", []);
        }catch(Exception $e){}
    }

    // URL pública da pasta assinatura desta empresa.
    // Prioridade: URL_ASSINATURA no .env > montada a partir da requisição (scheme + host + APP_PATH + CONTEX_PATH + /assinatura)
    function signatures_base_url(){
        $env = trim((string)($_ENV["URL_ASSINATURA"] ?? ""));
        if($env !== "") return rtrim($env, "/");

        $proto = $_SERVER["HTTP_X_FORWARDED_PROTO"] ?? ($_SERVER["REQUEST_SCHEME"] ?? "http");
        if(empty($proto) && !empty($_SERVER["HTTPS"]) && $_SERVER["HTTPS"] !== "off") $proto = "https";
        $host = $_SERVER["HTTP_X_FORWARDED_HOST"] ?? ($_SERVER["HTTP_HOST"] ?? "localhost");
        $appPath = rtrim((string)($_ENV["APP_PATH"] ?? ""), "/");
        $contex = rtrim((string)($_ENV["CONTEX_PATH"] ?? ""), "/");
        return "{$proto}://{$host}{$appPath}{$contex}/assinatura";
    }

    function signatures_user_from_token(){
        try{
            $decoded = validate_token($_ENV["APP_KEY"]);
        }catch(Exception $e){
            die($e->getMessage());
        }
        return intval($decoded->data->user_id);
    }

    function signatures_pending_query($extraWhere = ""){
        return
            "SELECT
                a.id                        AS id,
                a.token                     AS token,
                a.funcao                    AS funcao,
                a.ordem                     AS ordem,
                a.status                    AS status,
                a.app_lida_em               AS lida_em,
                s.id                        AS solicitacao_id,
                s.id_documento              AS id_documento,
                s.nome_arquivo_original     AS arquivo,
                s.data_solicitacao          AS data_solicitacao,
                s.expires_at                AS expires_at,
                s.status                    AS status_solicitacao,
                s.modo_envio                AS modo_envio,
                t.tipo_tx_nome              AS tipo,
                (SELECT COUNT(*) FROM assinantes a3 WHERE a3.id_solicitacao = s.id) AS total_signatarios
            FROM assinantes a
            JOIN solicitacoes_assinatura s ON s.id = a.id_solicitacao
            JOIN user u ON u.user_nb_entidade = a.enti_nb_id
            LEFT JOIN tipos_documentos t ON t.tipo_nb_id = s.tipo_documento_id
            WHERE u.user_nb_id = ?
              AND u.user_tx_status = 'ativo'
              AND LOWER(TRIM(a.status)) <> 'assinado'
              AND LOWER(TRIM(a.status)) <> 'dispensado'
              AND a.ordem = (
                    SELECT MIN(a2.ordem) FROM assinantes a2
                    WHERE a2.id_solicitacao = a.id_solicitacao
                      AND LOWER(TRIM(a2.status)) <> 'assinado'
                      AND LOWER(TRIM(a2.status)) <> 'dispensado'
              )
              AND LOWER(TRIM(s.status)) IN ('pendente','em_progresso')
              {$extraWhere}
            ORDER BY s.data_solicitacao DESC, s.id DESC";
    }

    function get_signatures($userId = null){
        signatures_ensure_schema();
        $tokenUser = signatures_user_from_token();
        // Segurança: só devolve as pendências do próprio usuário do token
        $userId = $tokenUser;

        $rows = get_data(signatures_pending_query(), [$userId]);
        $base = signatures_base_url();
        $nowUtc = gmdate("Y-m-d H:i:s");

        $out = [];
        foreach($rows as $r){
            $expirado = !empty($r["expires_at"]) && $r["expires_at"] !== "0000-00-00 00:00:00" && $r["expires_at"] < $nowUtc;
            // Só documentos com prazo válido entram nas notificações do app
            if($expirado) continue;
            $titulo = trim((string)($r["tipo"] ?? ""));
            if($titulo === "") $titulo = trim((string)($r["arquivo"] ?? ""));
            if($titulo === "") $titulo = "Documento " . $r["id_documento"];
            $modoEnvio = strtolower(trim((string)($r["modo_envio"] ?? "")));
            $urlDocumento = $base . "/assinar_via_link.php?token=" . urlencode((string)$r["token"]);
            // Documentos sem coleta de assinatura (notificação de visualização) abrem a
            // página de leitura no módulo de termos, que registra a auditoria do acesso.
            if($modoEnvio === "termo_notificacao"){
                $urlDocumento = dirname($base) . "/documentos/termos/visualizar_termo.php?token=" . urlencode((string)$r["token"]);
            }
            $out[] = [
                "id"                => intval($r["id"]),
                "solicitacaoID"     => intval($r["solicitacao_id"]),
                "idDocumento"       => $r["id_documento"],
                "titulo"            => $titulo,
                "arquivo"           => $r["arquivo"],
                "tipo"              => $r["tipo"],
                "funcao"            => $r["funcao"],
                "ordem"             => intval($r["ordem"]),
                "totalSignatarios"  => intval($r["total_signatarios"]),
                "dataSolicitacao"   => $r["data_solicitacao"],
                "expiraEm"          => $r["expires_at"],
                "expirado"          => $expirado,
                "lida"              => !empty($r["lida_em"]),
                "lidaEm"            => $r["lida_em"],
                "url"               => $urlDocumento,
            ];
        }

        header('Content-Type: application/json');
        echo json_encode($out);
        exit;
    }

    function get_signatures_count($userId = null){
        signatures_ensure_schema();
        $userId = signatures_user_from_token();
        $nowUtc = gmdate("Y-m-d H:i:s");

        $rows = get_data(signatures_pending_query(), [$userId]);
        $pendentes = 0; $naoLidas = 0;
        foreach($rows as $r){
            $expirado = !empty($r["expires_at"]) && $r["expires_at"] !== "0000-00-00 00:00:00" && $r["expires_at"] < $nowUtc;
            if($expirado) continue;
            $pendentes++;
            if(empty($r["lida_em"])) $naoLidas++;
        }

        header('Content-Type: application/json');
        echo json_encode(["pendentes" => $pendentes, "naoLidas" => $naoLidas]);
        exit;
    }

    function mark_signature_read($assinanteId){
        signatures_ensure_schema();
        $userId = signatures_user_from_token();
        $assinanteId = intval($assinanteId);
        if($assinanteId <= 0){
            http_response_code(400);
            header('Content-Type: application/json');
            echo json_encode(["status" => "error", "message" => "assinanteId inválido"]);
            exit;
        }

        // Só marca se o assinante pertence ao usuário do token
        $connect = new PDO("mysql:host=".$_ENV["DB_HOST"].";dbname=".$_ENV["DB_NAME"].";charset=utf8mb4", $_ENV["DB_USER"], $_ENV["DB_PASSWORD"]);
        $st = $connect->prepare(
            "UPDATE assinantes a
             JOIN user u ON u.user_nb_entidade = a.enti_nb_id
             SET a.app_lida_em = COALESCE(a.app_lida_em, NOW())
             WHERE a.id = ? AND u.user_nb_id = ?"
        );
        $st->execute([$assinanteId, $userId]);
        $ok = $st->rowCount() >= 0;

        header('Content-Type: application/json');
        echo json_encode(["status" => "success", "id" => $assinanteId, "updated" => $ok]);
        exit;
    }


    // =====================================================================
    // LOGIN POR RECONHECIMENTO FACIAL (app)
    //   POST /ws/loginFacial   campo: descritor (JSON array de 128 floats, gerado pelo face-api.js)
    //   Compara com user.user_tx_face_descriptor (mesmo cadastro facial do totem) e devolve {status,id,token,nome,username}
    //   GET  /ws/facial        página HTML (câmera + face-api.js) usada pela WebView do app
    // =====================================================================

    function make_login_facial(){
        header('Content-Type: application/json');

        $raw = trim(strval($_POST["descritor"] ?? ""));
        if($raw === ""){
            $json = json_decode(file_get_contents('php://input'), true);
            if(is_array($json) && isset($json["descritor"])){
                $raw = is_array($json["descritor"]) ? json_encode($json["descritor"]) : strval($json["descritor"]);
            }
        }
        $descritor = json_decode($raw, true);
        if(!is_array($descritor) || count($descritor) < 64){
            http_response_code(400);
            echo json_encode(["status" => "error", "message" => "Descritor facial inválido."]);
            exit;
        }
        $descritor = array_map('floatval', array_values($descritor));

        try{
            $col = get_data("SHOW COLUMNS FROM user LIKE 'user_tx_face_descriptor'");
            if(empty($col)){
                http_response_code(404);
                echo json_encode(["status" => "error", "message" => "Reconhecimento facial não configurado nesta empresa."]);
                exit;
            }
        }catch(Exception $e){}

        $rows = get_data(
            "SELECT user_nb_id, user_tx_nome, user_tx_login, user_tx_face_descriptor
             FROM user
             WHERE user_tx_status = 'ativo'
               AND user_tx_face_descriptor IS NOT NULL AND user_tx_face_descriptor <> ''
             LIMIT 5000"
        );

        // Mesmo critério do login_facial.php do totem
        $THRESHOLD = 0.38;
        $melhor = null; $melhorDist = PHP_FLOAT_MAX;
        $n = count($descritor);
        foreach($rows as $row){
            $banco = json_decode($row["user_tx_face_descriptor"], true);
            if(!is_array($banco) || count($banco) !== $n) continue;
            $soma = 0.0;
            foreach($banco as $i => $v){
                $d = floatval($v) - $descritor[$i];
                $soma += $d * $d;
            }
            $dist = sqrt($soma);
            if($dist < $melhorDist){ $melhorDist = $dist; $melhor = $row; }
        }

        if(!$melhor || $melhorDist > $THRESHOLD){
            http_response_code(401);
            echo json_encode([
                "status" => "error",
                "message" => "Rosto não reconhecido. Tente novamente ou use matrícula e senha.",
                "distancia" => $melhorDist === PHP_FLOAT_MAX ? null : round($melhorDist, 4)
            ]);
            exit;
        }

        $token = makeToken((object)$melhor, $_ENV["APP_KEY"]);
        http_response_code(200);
        echo json_encode([
            "status"    => "success",
            "id"        => intval($melhor["user_nb_id"]),
            "token"     => $token,
            "nome"      => $melhor["user_tx_nome"],
            "username"  => $melhor["user_tx_login"],
            "distancia" => round($melhorDist, 4)
        ]);
        exit;
    }

    function serve_facial_page(){
        $file = __DIR__ . "/facial.html";
        if(!file_exists($file)){ http_response_code(404); echo "facial.html not found"; exit; }
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        readfile($file);
        exit;
    }



    // =====================================================================
    // ATUALIZAÇÃO DO APP (Android)
    //   GET /ws/app/version -> versão ativa publicada em app_versao.php
    //   Os APKs ficam em ws/app/<arquivo> (servidos como arquivo estático)
    // =====================================================================
    function get_app_version(){
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        try{
            $tb = get_data("SHOW TABLES LIKE 'app_versao'");
            if(empty($tb)){
                echo json_encode(["status" => "success", "available" => false]);
                exit;
            }
            $rows = get_data(
                "SELECT apve_nb_versionCode, apve_tx_versionName, apve_tx_arquivo, apve_nb_tamanho, apve_tx_notas, apve_tx_obrigatoria, apve_tx_dataCadastro
                 FROM app_versao WHERE apve_tx_status = 'ativo' ORDER BY apve_nb_versionCode DESC LIMIT 1"
            );
            if(empty($rows)){
                echo json_encode(["status" => "success", "available" => false]);
                exit;
            }
            $v = $rows[0];
            $arquivo = basename(strval($v["apve_tx_arquivo"]));
            $path = __DIR__ . "/app/" . $arquivo;
            if(!is_file($path)){
                echo json_encode(["status" => "success", "available" => false, "message" => "APK não encontrado no servidor"]);
                exit;
            }
            $proto = $_SERVER["HTTP_X_FORWARDED_PROTO"] ?? ($_SERVER["REQUEST_SCHEME"] ?? "http");
            $host = $_SERVER["HTTP_X_FORWARDED_HOST"] ?? ($_SERVER["HTTP_HOST"] ?? "localhost");
            $base = "{$proto}://{$host}" . rtrim((string)($_ENV["APP_PATH"] ?? ""), "/") . rtrim((string)($_ENV["CONTEX_PATH"] ?? ""), "/") . "/ws/app/";
            echo json_encode([
                "status"      => "success",
                "available"   => true,
                "versionCode" => intval($v["apve_nb_versionCode"]),
                "versionName" => $v["apve_tx_versionName"],
                "url"         => $base . rawurlencode($arquivo),
                "size"        => intval($v["apve_nb_tamanho"] ?: filesize($path)),
                "sha256"      => hash_file('sha256', $path),
                "notes"       => $v["apve_tx_notas"],
                "mandatory"   => ($v["apve_tx_obrigatoria"] === 'sim'),
                "publishedAt" => $v["apve_tx_dataCadastro"],
            ]);
        }catch(Exception $e){
            echo json_encode(["status" => "error", "available" => false, "message" => $e->getMessage()]);
        }
        exit;
    }
