<?php
# Name: Example
$var_a049a190_n_num = 1;
$var_a049a190_base_path_str = realpath(dirname(__FILE__, $var_a049a190_n_num));
$var_a049a190_source_path_str = $var_a049a190_base_path_str . '/Source';
while (is_dir($var_a049a190_source_path_str) !== TRUE) {
	$var_a049a190_n_num++;
	$var_a049a190_base_path_str = realpath(dirname(__FILE__, $var_a049a190_n_num));
	$var_a049a190_source_path_str = $var_a049a190_base_path_str . '/Source';
	if ($var_a049a190_n_num > 50){
		exit(1);
	}
}
require_once $var_a049a190_base_path_str . '/Source/ritchey&ai_words_ai_build_model_i1783616300_v0.1.php';
require_once $var_a049a190_base_path_str . '/Source/ritchey&ai_words_ai_run_model_i1783616300_v0.1.php';
// Check if model exists, and if it doesn't, build one from the training data
if (file_exists("{$var_a049a190_base_path_str}/Temporary/model.zip") === FALSE){
	$var_a049a190_return_uns = buildModelTextV1("{$var_a049a190_base_path_str}/Demo/Training Data", "{$var_a049a190_base_path_str}/Temporary/model.zip", 24);
}
// Prompt user for input bytes, and generation length, and run model
function fun_a049a190_prompt_i1_v1($var_a049a190_message_str)
{
    echo $var_a049a190_message_str;
    return trim(fgets(STDIN));
}
$var_a049a190_input_str = fun_a049a190_prompt_i1_v1("Input String: ");
$var_a049a190_generation_length_num = intval(fun_a049a190_prompt_i1_v1("Generation Length: "));
if (file_exists("{$var_a049a190_base_path_str}/Temporary/model.zip") === TRUE){
	$var_a049a190_return_uns = runModelTextV1("{$var_a049a190_base_path_str}/Temporary/model.zip", $var_a049a190_input_str, $var_a049a190_generation_length_num, 1.0, 50, 0.95, 0, 32, true, 1.2, 48, "no_boundary", []);
} else {
	$var_a049a190_return_uns = FALSE;
}
// End
if ($var_a049a190_return_uns == TRUE){
	echo $var_a049a190_return_uns . PHP_EOL;
} else {
	echo "FALSE" . PHP_EOL;
}
?>