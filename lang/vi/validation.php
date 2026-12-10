<?php

return [
    'accepted' => ':attribute phải được chấp nhận.',
    'alpha_dash' => ':attribute chỉ được chứa chữ cái, chữ số, dấu gạch ngang và dấu gạch dưới.',
    'confirmed' => 'Giá trị xác nhận của :attribute không khớp.',
    'email' => ':attribute phải là một địa chỉ email hợp lệ.',
    'max' => [
        'array' => ':attribute không được có quá :max mục.',
        'file' => ':attribute không được lớn hơn :max kilobyte.',
        'numeric' => ':attribute không được lớn hơn :max.',
        'string' => ':attribute không được dài quá :max ký tự.',
    ],
    'min' => [
        'array' => ':attribute phải có ít nhất :min mục.',
        'file' => ':attribute phải có dung lượng ít nhất :min kilobyte.',
        'numeric' => ':attribute phải ít nhất là :min.',
        'string' => ':attribute phải có ít nhất :min ký tự.',
    ],
    'password' => [
        'letters' => 'Mật khẩu phải có ít nhất một chữ cái.',
        'mixed' => 'Mật khẩu phải có cả chữ hoa và chữ thường.',
        'numbers' => 'Mật khẩu phải có ít nhất một chữ số.',
        'symbols' => 'Mật khẩu phải có ít nhất một ký hiệu.',
        'uncompromised' => 'Mật khẩu này đã xuất hiện trong dữ liệu bị lộ. Hãy chọn mật khẩu khác.',
    ],
    'required' => 'Vui lòng nhập :attribute.',
    'string' => ':attribute phải là văn bản.',
    'unique' => ':attribute đã được sử dụng.',

    'attributes' => [
        'name' => 'tên hiển thị',
        'username' => 'tên người chơi',
        'email' => 'email',
        'password' => 'mật khẩu',
        'password_confirmation' => 'mật khẩu xác nhận',
    ],
];
